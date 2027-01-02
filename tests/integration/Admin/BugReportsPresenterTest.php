<?php

declare(strict_types=1);

namespace Admin;

use App\Components\Grids\GridFactory;
use App\Model\BugReport\BugReportNotificationService;
use App\Model\BugReport\BugReportScreenshotStorage;
use App\Model\BugReport\Entity\TechnicalErrorReport;
use App\Model\BugReport\GitHubIssueService;
use App\Model\BugReport\Manager\TechnicalErrorReportManager;
use App\Model\BugReport\Repository\TechnicalErrorReportRepository;
use App\Model\BugReport\VikunjaTaskService;
use App\Model\Mail\SystemMailer;
use App\Model\Services\TemplateFactory;
use App\Presentation\Admin\BugReports\BugReportsPresenter;
use ArrayObject;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as ApiResponse;
use IntegrationTest;
use Latte\Engine;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Mockery;
use Nette\Application\AbortException;
use Nette\Application\IPresenterFactory;
use Nette\Application\Routers\SimpleRouter;
use Nette\Application\UI\Control;
use Nette\Bridges\ApplicationLatte\DefaultTemplate;
use Nette\Bridges\ApplicationLatte\LatteFactory;
use Nette\Forms\Form;
use Nette\Http\Request;
use Nette\Http\Response;
use Nette\Http\Session;
use Nette\Http\SessionSection;
use Nette\Http\UrlScript;
use Nette\Mail\Mailer;
use Nette\Utils\Arrays;
use ReflectionProperty;
use stdClass;

use function array_map;
use function array_values;

final class BugReportsPresenterTest extends IntegrationTest
{
    private DefaultTemplate $template;

    /** @return string[] */
    protected function getTestedAggregateRoots(): array
    {
        return [TechnicalErrorReport::class];
    }

    public function testReportCanBeSentToGitHubAndVikunjaIndependently(): void
    {
        $reportId = $this->saveReport();

        // GitHub is down, the task in Vikunja is created anyway.
        $this->submit('gitHubIssueForm', ['id' => $reportId], [new ApiResponse(500)], []);
        $this->submit('vikunjaTaskForm', ['id' => $reportId], [], [new ApiResponse(201, [], '{"id":123,"identifier":"#45"}')]);

        $report = $this->loadReport($reportId);
        self::assertFalse($report->hasGitHubIssue());
        self::assertNotNull($report->getGitHubSyncError());
        self::assertTrue($report->hasVikunjaTask());
        self::assertSame(123, $report->getVikunjaTaskId());
        self::assertSame('#45', $report->getVikunjaTaskIdentifier());
        self::assertSame('https://ukoly.example.test/tasks/123', $report->getVikunjaTaskUrl());
        self::assertNotNull($report->getVikunjaTaskCreatedAt());
        self::assertNull($report->getVikunjaSyncError());
        self::assertSame([['Úkol ve Vikunji byl vytvořen.', 'success']], $this->flashes());

        // The issue can still be created later and keeps the task.
        $this->submit('gitHubIssueForm', ['id' => $reportId], [new ApiResponse(201, [], '{"number":42,"html_url":"https://github.com/skaut/h/issues/42"}')], []);

        $report = $this->loadReport($reportId);
        self::assertSame(42, $report->getGitHubIssueNumber());
        self::assertSame(123, $report->getVikunjaTaskId());
    }

    public function testFailedTaskCanBeCreatedAgainButNotTwice(): void
    {
        $reportId = $this->saveReport();

        $this->submit('vikunjaTaskForm', ['id' => $reportId], [], [new ApiResponse(401)]);

        $report = $this->loadReport($reportId);
        self::assertFalse($report->hasVikunjaTask());
        self::assertStringContainsString('401', (string) $report->getVikunjaSyncError());
        self::assertNull($report->getGitHubSyncError());

        $this->submit('vikunjaTaskForm', ['id' => $reportId], [], [new ApiResponse(201, [], '{"id":123,"identifier":"#45"}')]);
        self::assertSame(123, $this->loadReport($reportId)->getVikunjaTaskId());

        // No response is prepared, so a request would fail.
        $this->submit('vikunjaTaskForm', ['id' => $reportId], [], []);
        self::assertSame([['Úkol ve Vikunji už je u hlášení uložený.', 'info']], $this->flashes());
        self::assertNull($this->loadReport($reportId)->getVikunjaSyncError());
    }

    public function testFailedLabelKeepsTheCreatedTask(): void
    {
        $reportId = $this->saveReport();

        $this->submit(
            'vikunjaTaskForm',
            ['id' => $reportId],
            [],
            [new ApiResponse(201, [], '{"id":123,"identifier":"#45"}'), new ApiResponse(403)],
            vikunjaLabelIds: ['3'],
        );

        $report = $this->loadReport($reportId);
        self::assertSame(123, $report->getVikunjaTaskId());
        self::assertNull($report->getVikunjaSyncError());
        self::assertCount(1, $this->flashes());
        self::assertStringStartsWith('Úkol ve Vikunji byl vytvořen, ale štítky se nepodařilo přidat: ', $this->flashes()[0][0]);
        self::assertSame('warning', $this->flashes()[0][1]);
    }

    public function testReplyIsCommentedInBothPlacesEvenIfOneFails(): void
    {
        $reportId = $this->saveReport(static function (TechnicalErrorReport $report): void {
            $report->markGitHubIssueCreated(42, 'https://github.com/skaut/h/issues/42');
            $report->markVikunjaTaskCreated(123, '#45', 'https://ukoly.example.test/tasks/123');
        });

        $this->submit(
            'replyForm',
            ['id' => $reportId, 'message' => 'Prosíme o doplnění.'],
            [new ApiResponse(500)],
            [new ApiResponse(201, [], '{"id":678}')],
        );

        $reply = $this->loadReport($reportId)->getReplies()[0];
        self::assertNull($reply->getGitHubCommentUrl());
        self::assertNotNull($reply->getGitHubCommentError());
        self::assertSame('https://ukoly.example.test/tasks/123#comment-678', $reply->getVikunjaCommentUrl());
        self::assertNull($reply->getVikunjaCommentError());

        $this->submit(
            'replyForm',
            ['id' => $reportId, 'message' => 'Ještě jedna otázka.'],
            [new ApiResponse(201, [], '{"html_url":"https://github.com/skaut/h/issues/42#issuecomment-1"}')],
            [new ApiResponse(500)],
        );

        $replies = $this->loadReport($reportId)->getReplies();
        self::assertCount(2, $replies);
        $reply = $replies[0]->getMessage() === 'Ještě jedna otázka.' ? $replies[0] : $replies[1];
        self::assertSame('https://github.com/skaut/h/issues/42#issuecomment-1', $reply->getGitHubCommentUrl());
        self::assertNotNull($reply->getVikunjaCommentError());
        self::assertCount(1, $this->flashes(), 'vedle varování se neukáže hláška o úspěchu');
        self::assertStringStartsWith('Odpověď autorovi hlášení byla odeslána, ale komentář do Vikunje se nepodařilo přidat: ', $this->flashes()[0][0]);
    }

    protected function _after(): void
    {
        Mockery::close();

        parent::_after();
    }

    /**
     * Runs the handler of a successfully submitted form in a new presenter.
     *
     * @param array<string, int|string> $values
     * @param list<ApiResponse>         $gitHubResponses
     * @param list<ApiResponse>         $vikunjaResponses
     * @param list<string>              $vikunjaLabelIds
     */
    private function submit(
        string $formName,
        array $values,
        array $gitHubResponses,
        array $vikunjaResponses,
        array $vikunjaLabelIds = [],
    ): void {
        $mailer = Mockery::mock(Mailer::class);
        $mailer->allows('send');
        $latteFactory = Mockery::mock(LatteFactory::class);
        $latteFactory->allows('create')->andReturn(new Engine());
        $presenterFactory = Mockery::mock(IPresenterFactory::class);
        $presenterFactory->allows('getPresenterClass')->andReturn(BugReportsPresenter::class);

        $presenter = new BugReportsPresenter(
            new TechnicalErrorReportRepository($this->entityManager),
            new TechnicalErrorReportManager($this->entityManager),
            new BugReportNotificationService(
                new SystemMailer($mailer, false, false, 'http://localhost', new TemplateFactory($latteFactory)),
                ['admin@example.test'],
                'http://localhost',
            ),
            new BugReportScreenshotStorage(
                new Filesystem(new LocalFilesystemAdapter(codecept_output_dir())),
                codecept_output_dir(),
            ),
            new GitHubIssueService(
                $this->createClient($gitHubResponses),
                ['token' => 'test-token', 'owner' => 'skaut', 'repository' => 'h'],
            ),
            new VikunjaTaskService(
                $this->createClient($vikunjaResponses),
                ['url' => 'https://ukoly.example.test', 'token' => 'tk_test', 'projectId' => '9', 'labelIds' => $vikunjaLabelIds],
            ),
            new GridFactory(),
        );
        $presenter->setParent(null, 'Admin:BugReports');
        $presenter->injectPrimary(
            new Request(new UrlScript('http://localhost/')),
            new Response(),
            $presenterFactory,
            new SimpleRouter(),
            $this->createSession(),
        );
        $this->template = new DefaultTemplate(new Engine());
        (new ReflectionProperty(Control::class, 'template'))->setValue($presenter, $this->template);

        $form = $presenter->getComponent($formName);
        self::assertInstanceOf(Form::class, $form);
        $form->setValues($values);

        try {
            Arrays::invoke($form->onSuccess, $form);
            self::fail('Formulář má skončit přesměrováním.');
        } catch (AbortException) {
        }
    }

    /** @param list<ApiResponse> $responses */
    private function createClient(array $responses): Client
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
    }

    private function createSession(): Session
    {
        /** @var ArrayObject<string, mixed> $data */
        $data = new ArrayObject();
        $section = Mockery::mock(SessionSection::class);
        $section->allows('get')->andReturnUsing(static fn (string $name): mixed => $data[$name] ?? null);
        $section->allows('set')->andReturnUsing(static function (string $name, mixed $value) use ($data): void {
            $data[$name] = $value;
        });

        $session = Mockery::mock(Session::class);
        $session->allows('start');
        $session->allows('hasSection')->andReturn(true);
        $session->allows('getSection')->andReturn($section);

        return $session;
    }

    /** @return list<array{string, string}> text and type of each message shown by the last form */
    private function flashes(): array
    {
        return array_map(
            static fn (stdClass $flash): array => [(string) $flash->message, (string) $flash->type],
            array_values($this->template->getParameters()['flashes'] ?? []),
        );
    }

    /** @param (callable(TechnicalErrorReport): void)|null $setUp */
    private function saveReport(?callable $setUp = null): int
    {
        $report = new TechnicalErrorReport(
            'Nefunguje export.',
            'https://h.skauting.cz/akce/123',
            1882,
            'Jana Kvapilová',
            'jana.kvapilova@example.test',
            117123,
            'Hospodář střediska',
            23378,
            'Středisko Test',
            '127.0.0.1',
            'Test browser',
            'test-release',
            [],
        );
        if ($setUp !== null) {
            $setUp($report);
        }
        $this->entityManager->persist($report);
        $this->entityManager->flush();

        return $report->getId();
    }

    /** Reads the report from the database, not from the memory of the entity manager. */
    private function loadReport(int $id): TechnicalErrorReport
    {
        $this->entityManager->clear();
        $report = $this->entityManager->find(TechnicalErrorReport::class, $id);
        self::assertInstanceOf(TechnicalErrorReport::class, $report);

        return $report;
    }
}
