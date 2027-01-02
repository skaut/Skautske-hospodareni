<?php

declare(strict_types=1);

namespace App\Model\BugReport;

use App\Model\BugReport\Entity\TechnicalErrorReport;
use Codeception\Test\Unit;
use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

use function json_decode;

/** @phpstan-type Config array{url?: string|null, token?: string|null, projectId?: string|null, labelIds?: list<string>} */
final class VikunjaTaskServiceTest extends Unit
{
    private const CONFIG = [
        'url' => 'https://ukoly.example.test/',
        'token' => 'tk_test',
        'projectId' => '9',
        'labelIds' => [],
    ];

    /** @var list<RequestInterface> */
    private array $requests = [];

    public function testCreateTaskSendsReportToTheProject(): void
    {
        $service = $this->createService([new Response(201, [], '{"id":123,"identifier":"#45","index":45}')]);

        $task = $service->createTask($this->createReport('Nefunguje export.'));

        self::assertSame(123, $task->id);
        self::assertSame('#45', $task->identifier);
        self::assertSame('https://ukoly.example.test/tasks/123', $task->url);

        self::assertCount(1, $this->requests);
        $request = $this->requests[0];
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('https://ukoly.example.test/api/v1/projects/9/tasks', (string) $request->getUri());
        self::assertSame('Bearer tk_test', $request->getHeaderLine('Authorization'));
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));

        self::assertSame(
            [
                'title' => 'Hlášení technické chyby ze Skautského hospodaření',
                'description' => '<p>Automatický úkol ze Skautského hospodaření.</p>'
                    .'<h2>Hlášení</h2>'
                    .'<ul>'
                    .'<li><p>Nahlášeno: 2027-01-02 10:20:30 +01:00</p></li>'
                    .'<li><p>Uživatel: Jana Kvapilová (ID 1882)</p></li>'
                    .'<li><p>URL chyby: <a href="https://h.skauting.cz/akce/123">https://h.skauting.cz/akce/123</a></p></li>'
                    .'<li><p>Release: test-release</p></li>'
                    .'</ul>'
                    .'<h2>Popis</h2>'
                    .'<p>Nefunguje export.</p>',
            ],
            $this->payload($request),
            'e-mail, role, jednotka, IP adresa, screenshot ani diagnostika se do úkolu neposílají',
        );
    }

    public function testReportTextCannotAddHtmlToTheTask(): void
    {
        $service = $this->createService([new Response(201, [], '{"id":123,"identifier":"#45"}')]);

        $service->createTask($this->createReport(
            "<img src=x onerror=alert(1)>\r\nDruhý řádek",
            'javascript:alert("x")',
        ));

        $description = $this->payload($this->requests[0])['description'];
        self::assertStringContainsString('<p>&lt;img src=x onerror=alert(1)&gt;<br>Druhý řádek</p>', $description);
        self::assertStringContainsString('URL chyby: javascript:alert(&quot;x&quot;)</p>', $description);
        self::assertStringNotContainsString('<a ', $description, 'odkaz se tvoří jen z webové adresy');
    }

    public function testTaskWithoutIdentifierIsNamedByItsId(): void
    {
        $service = $this->createService([new Response(201, [], '{"id":123}')]);

        self::assertSame('#123', $service->createTask($this->createReport())->identifier);
    }

    public function testEveryConfiguredLabelIsAddedToTheTask(): void
    {
        $service = $this->createService(
            [new Response(201, [], '{"label_id":3}'), new Response(201, [], '{"label_id":7}')],
            ['labelIds' => ['3', 'bug', '7']] + self::CONFIG,
        );

        $service->addLabels(new VikunjaTask(123, '#45', 'https://ukoly.example.test/tasks/123'));

        self::assertCount(2, $this->requests, 'štítek bez číselného ID se přeskočí');
        foreach ([3, 7] as $index => $labelId) {
            self::assertSame('PUT', $this->requests[$index]->getMethod());
            self::assertSame('https://ukoly.example.test/api/v1/tasks/123/labels', (string) $this->requests[$index]->getUri());
            self::assertSame(['label_id' => $labelId], $this->payload($this->requests[$index]));
        }
    }

    public function testNoLabelRequestIsSentWithoutConfiguredLabels(): void
    {
        $this->createService([])->addLabels(new VikunjaTask(123, '#45', 'https://ukoly.example.test/tasks/123'));

        self::assertSame([], $this->requests);
    }

    public function testReplyIsAddedAsCommentWithItsOwnUrl(): void
    {
        $service = $this->createService([new Response(201, [], '{"id":678,"comment":"…"}')]);
        $report = $this->createReport();
        $report->markVikunjaTaskCreated(123, '#45', 'https://ukoly.example.test/tasks/123');

        $url = $service->addReplyComment($report, "Prosíme o doplnění.\n<b>Děkujeme</b>");

        self::assertSame('https://ukoly.example.test/tasks/123#comment-678', $url);
        self::assertSame('PUT', $this->requests[0]->getMethod());
        self::assertSame('https://ukoly.example.test/api/v1/tasks/123/comments', (string) $this->requests[0]->getUri());
        self::assertSame(
            [
                'comment' => '<p>Admin odeslal uživateli odpověď ze systému.</p>'
                    ."<pre><code>Prosíme o doplnění.\n&lt;b&gt;Děkujeme&lt;/b&gt;</code></pre>",
            ],
            $this->payload($this->requests[0]),
        );
    }

    public function testReplyNeedsExistingTask(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Technical error report has no Vikunja task.');

        $this->createService([])->addReplyComment($this->createReport(), 'Odpověď');
    }

    /** @return array<string, array{Config}> */
    public static function incompleteConfigurations(): array
    {
        return [
            'no token' => [['token' => null]],
            'blank token' => [['token' => ' ']],
            'no URL' => [['url' => null]],
            'no project' => [['projectId' => null]],
            'project is not a number' => [['projectId' => 'hospodareni']],
        ];
    }

    /**
     * @param Config $config
     *
     * @dataProvider incompleteConfigurations
     */
    public function testUnconfiguredServiceRefusesToCreateTask(array $config): void
    {
        $service = $this->createService([], $config + self::CONFIG);

        self::assertFalse($service->isConfigured());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Vikunja integration is not configured.');

        $service->createTask($this->createReport());
    }

    /** @return array<string, array{Response, non-empty-string}> */
    public static function failedResponses(): array
    {
        return [
            'expired token' => [
                new Response(401, [], '{"code":11,"message":"missing, malformed, expired or otherwise invalid token provided"}'),
                'Vikunja API request failed: ',
            ],
            'not JSON' => [new Response(200, [], '<html>'), 'Vikunja API response could not be processed: '],
            'JSON without object' => [new Response(200, [], '"ok"'), 'Vikunja returned an invalid JSON response.'],
            'no ID' => [new Response(201, [], '{"title":"Hlášení"}'), 'Vikunja returned a response without an ID.'],
        ];
    }

    /**
     * @param non-empty-string $expectedMessage
     *
     * @dataProvider failedResponses
     */
    public function testFailedResponseIsReported(Response $response, string $expectedMessage): void
    {
        $service = $this->createService([$response]);

        try {
            $service->createTask($this->createReport());
            self::fail('Očekává se výjimka.');
        } catch (RuntimeException $e) {
            self::assertStringStartsWith($expectedMessage, $e->getMessage());
            self::assertStringNotContainsString('tk_test', $e->getMessage(), 'token se nesmí ukázat v hlášce');
        }
    }

    /**
     * @param list<Response> $responses
     * @param Config         $config
     */
    private function createService(array $responses, array $config = self::CONFIG): VikunjaTaskService
    {
        $handlerStack = HandlerStack::create(new MockHandler($responses));
        $handlerStack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->requests[] = $request;
        }));

        return new VikunjaTaskService(new Client(['handler' => $handlerStack]), $config);
    }

    /** @return array<string, mixed> */
    private function payload(RequestInterface $request): array
    {
        return json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function createReport(
        string $description = 'Nefunguje export.',
        ?string $reportedUrl = 'https://h.skauting.cz/akce/123',
    ): TechnicalErrorReport {
        return new TechnicalErrorReport(
            $description,
            $reportedUrl,
            1882,
            'Jana Kvapilová',
            'jana.kvapilova@example.test',
            117123,
            'Středisko: správce akcí - 623.21',
            23378,
            'středisko Pozořice',
            '127.0.0.1',
            'Test browser',
            'test-release',
            ['browser' => ['viewport' => ['innerWidth' => 1200]]],
            new DateTimeImmutable('2027-01-02 10:20:30 +01:00'),
            'bug-reports/screenshot.jpg',
            'screenshot.jpg',
            'image/jpeg',
            12,
        );
    }
}
