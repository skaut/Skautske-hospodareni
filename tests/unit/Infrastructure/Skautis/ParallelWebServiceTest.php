<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use Codeception\Test\Unit;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Http\Message\RequestInterface;
use ReflectionClass;
use Skautis\SkautisQuery;
use Skautis\Wsdl\PermissionException;
use Skautis\Wsdl\WebService;

use function array_combine;
use function array_keys;
use function array_map;
use function count;
use function max;
use function preg_match;
use function range;
use function sprintf;

use const SOAP_1_2;
use const WSDL_CACHE_NONE;

final class ParallelWebServiceTest extends Unit
{
    /** @var list<RequestInterface> */
    private array $sentRequests = [];

    private int $runningRequests = 0;

    private int $mostRunningRequests = 0;

    private TestHandler $log;

    protected function _before(): void
    {
        $this->log = new TestHandler();
    }

    public function testAnswersBelongToTheirCallsAndAtMostFiveRequestsRunAtOnce(): void
    {
        $service = $this->createService(fn (int $personId): Response => $this->contacts($personId));

        $answers = $service->callAll('PersonContactAll', $this->calls(range(1, 12)));

        self::assertCount(12, $this->sentRequests);
        self::assertSame(5, $this->mostRunningRequests);
        self::assertFalse($this->log->hasWarningRecords());
        self::assertCount(12, $answers);
        foreach (range(1, 12) as $personId) {
            self::assertEquals([(object) ['ID' => $personId, 'Value' => $personId.'@example.com']], $answers['person'.$personId]);
        }
    }

    /** PHP in the console on the server has no soap extension and still loads every class, e.g. to generate proxies. */
    public function testClientCanBeLoadedWithoutSoapExtension(): void
    {
        self::assertFalse((new ReflectionClass(ParallelSoapClient::class))->getParentClass());
    }

    /** The request must look the same as the one sent by SoapClient itself. */
    public function testRequestIsBuiltBySoapClient(): void
    {
        $service = $this->createService(fn (int $personId): Response => $this->contacts($personId));

        $service->callAll('personContactAll', $this->calls([7]));

        $request = $this->sentRequests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('http://skautis.invalid/OrganizationUnit.asmx', (string) $request->getUri());
        self::assertSame(
            'application/soap+xml; charset=utf-8; action="https://is.skaut.cz/PersonContactAll"',
            $request->getHeaderLine('Content-Type'),
        );
        $body = (string) $request->getBody();
        self::assertStringContainsString('http://www.w3.org/2003/05/soap-envelope', $body);
        self::assertMatchesRegularExpression('~ID_Login>login</[^>]*ID_Login>~', $body);
        self::assertMatchesRegularExpression('~ID_Person>7</[^>]*ID_Person>~', $body);
    }

    public function testMissingPermissionIsReturnedAndOtherFaultIsLeftToOrdinaryCall(): void
    {
        $service = $this->createService(fn (int $personId): Response => match ($personId) {
            2 => $this->fault('Nemáte oprávnění k akci OU_PersonContact_ALL'),
            3 => $this->fault('Uživatel byl odhlášen'),
            default => $this->contacts($personId),
        });
        $events = ['success' => 0, 'failure' => 0];
        $service->subscribe((string) WebService::EVENT_SUCCESS, static function (SkautisQuery $_query) use (&$events): void {
            ++$events['success'];
        });
        $service->subscribe((string) WebService::EVENT_FAILURE, static function (SkautisQuery $_query) use (&$events): void {
            ++$events['failure'];
        });

        $answers = $service->callAll('PersonContactAll', $this->calls([1, 2, 3, 4]));

        self::assertSame(['person1', 'person2', 'person4'], array_keys($answers));
        self::assertInstanceOf(PermissionException::class, $answers['person2']);
        self::assertSame(['success' => 2, 'failure' => 2], $events);
    }

    /** @return array<string, array{callable(RequestInterface): Response}> */
    public function getOutages(): array
    {
        return [
            'no connection' => [static fn (RequestInterface $request): Response => throw new ConnectException('Could not connect', $request)],
            'error page' => [static fn (): Response => new Response(503, ['Content-Type' => 'text/html'], '<h1>Service Unavailable</h1>')],
            'empty answer' => [static fn (): Response => new Response(200, ['Content-Type' => 'application/soap+xml'])],
        ];
    }

    /**
     * @dataProvider getOutages
     *
     * @param callable(RequestInterface): Response $outage
     */
    public function testNoMoreRequestsAreSentDuringOutage(callable $outage): void
    {
        $service = $this->createService(static fn (int $_personId, RequestInterface $request): Response => $outage($request));

        self::assertSame([], $service->callAll('PersonContactAll', $this->calls(range(1, 50))));
        self::assertLessThanOrEqual(SoapRequestPool::CONCURRENCY + 1, count($this->sentRequests));
        self::assertTrue($this->log->hasWarningThatContains('Skautis parallel calls were not all answered.'));
    }

    /** @param callable(int, RequestInterface): Response $answer by person ID */
    private function createService(callable $answer): ParallelWebService
    {
        $handler = function (RequestInterface $request) use ($answer): PromiseInterface {
            $this->sentRequests[] = $request;
            $this->mostRunningRequests = max($this->mostRunningRequests, ++$this->runningRequests);

            $promise = new Promise(function () use (&$promise, $answer, $request): void {
                --$this->runningRequests;

                if (! $promise instanceof Promise || preg_match('~ID_Person>(\d+)<~', (string) $request->getBody(), $matches) !== 1) {
                    throw new LogicException('Unexpected request.');
                }

                try {
                    $promise->resolve($answer((int) $matches[1], $request));
                } catch (ConnectException $exception) {
                    $promise->reject($exception);
                }
            });

            return $promise;
        };

        return new ParallelWebService(
            __DIR__.'/fixtures/organization.wsdl',
            ['ID_Login' => 'login', 'soap_version' => SOAP_1_2, 'encoding' => 'utf-8', 'cache_wsdl' => WSDL_CACHE_NONE],
            new SoapRequestPool(new Client(['handler' => $handler])),
            new Logger('test', [$this->log]),
        );
    }

    /**
     * @param int[] $personIds
     *
     * @return array<string, mixed[]>
     */
    private function calls(array $personIds): array
    {
        return array_combine(
            array_map(static fn (int $personId): string => 'person'.$personId, $personIds),
            array_map(static fn (int $personId): array => [['ID_Person' => $personId]], $personIds),
        );
    }

    private function contacts(int $personId): Response
    {
        return $this->soapResponse(200, sprintf(
            '<PersonContactAllResponse xmlns="https://is.skaut.cz/"><PersonContactAllResult><PersonContactAllOutput>'
            .'<ID>%1$d</ID><Value>%1$d@example.com</Value>'
            .'</PersonContactAllOutput></PersonContactAllResult></PersonContactAllResponse>',
            $personId,
        ));
    }

    private function fault(string $message): Response
    {
        return $this->soapResponse(500, sprintf(
            '<soap:Fault><soap:Code><soap:Value>soap:Receiver</soap:Value></soap:Code>'
            .'<soap:Reason><soap:Text xml:lang="en">%s</soap:Text></soap:Reason></soap:Fault>',
            $message,
        ));
    }

    private function soapResponse(int $status, string $content): Response
    {
        return new Response($status, ['Content-Type' => 'application/soap+xml; charset=utf-8'], sprintf(
            '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://www.w3.org/2003/05/soap-envelope">'
            .'<soap:Body>%s</soap:Body></soap:Envelope>',
            $content,
        ));
    }
}
