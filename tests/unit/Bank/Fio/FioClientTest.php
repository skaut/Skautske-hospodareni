<?php

declare(strict_types=1);

namespace App\Model\Bank\Fio;

use App\Model\Bank\Entity\BankAccount;
use App\Model\Bank\Exception\BankStatementUnavailable;
use App\Model\Bank\Exception\BankTimeLimit;
use App\Model\Bank\Exception\BankTimeout;
use App\Model\Bank\Services\BankTransactionKeyGenerator;
use App\Model\Payment\TokenNotSet;
use Cake\Chronos\ChronosDate;
use Codeception\Test\Unit;
use Exception;
use FioApi\Download\Downloader;
use FioApi\Exceptions\InternalErrorException;
use FioApi\Exceptions\TooGreedyException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Mockery as m;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function sprintf;

class FioClientTest extends Unit
{
    public function testBankAccountWithoutTokenThrowsException(): void
    {
        $factory = m::mock(IDownloaderFactory::class);
        $fio = new FioClient($factory, new NullLogger(), new BankTransactionKeyGenerator());

        $this->expectException(TokenNotSet::class);

        $fio->getTransactions(
            ChronosDate::today(),
            ChronosDate::today(),
            $this->mockAccount(null),
        );
    }

    public function testTooGreedyExceptionResultsInLimitException(): void
    {
        $since = ChronosDate::today();
        $until = ChronosDate::today();

        $downloader = m::mock(Downloader::class);
        $downloader->shouldReceive('downloadFromTo')
            ->with($since->toNative(), $until->toNative())
            ->once()
            ->andThrow(TooGreedyException::class);

        $factory = $this->buildDownloaderFactory($downloader);
        $fio = new FioClient($factory, new NullLogger(), new BankTransactionKeyGenerator());

        $this->expectException(BankTimeLimit::class);

        $fio->getTransactions($since, $until, $this->mockAccount());
    }

    public function testGeneralApiErrorExceptionResultsInTimeoutException(): void
    {
        $since = ChronosDate::today();
        $until = ChronosDate::today();

        $downloader = m::mock(Downloader::class);
        $downloader->shouldReceive('downloadFromTo')
            ->with($since->toNative(), $until->toNative())
            ->once()
            ->andThrow(TransferException::class);

        $factory = $this->buildDownloaderFactory($downloader);
        $fio = new FioClient($factory, new NullLogger(), new BankTransactionKeyGenerator());

        $this->expectException(BankTimeout::class);

        $fio->getTransactions($since, $until, $this->mockAccount());
    }

    public function testInternalErrorResultsInTimeoutException(): void
    {
        $since = ChronosDate::today();
        $until = ChronosDate::today();

        $downloader = m::mock(Downloader::class);
        $downloader->shouldReceive('downloadFromTo')
            ->with($since->toNative(), $until->toNative())
            ->once()
            ->andThrow(InternalErrorException::class);

        $factory = $this->buildDownloaderFactory($downloader);
        $fio = new FioClient($factory, new NullLogger(), new BankTransactionKeyGenerator());

        $this->expectException(BankTimeout::class);

        $fio->getTransactions($since, $until, $this->mockAccount());
    }

    /** @return array<string, array{callable(RequestInterface): (Response|Exception), class-string<Exception>, non-empty-string}> */
    public static function bankFailures(): array
    {
        return [
            'JSON without the statement' => [
                static fn (): Response => new Response(200, [], '{}'),
                BankStatementUnavailable::class,
                'Bank account #10 request failed: The Fio API response does not contain accountStatement.',
            ],
            'page instead of JSON' => [
                static fn (): Response => new Response(200, [], '<html lang="cs"></html>'),
                BankStatementUnavailable::class,
                'Bank account #10 request failed: The Fio API response is not valid JSON. (Syntax error)',
            ],
            'no connection' => [
                static fn (RequestInterface $request): Exception => new ConnectException(
                    sprintf('cURL error 28: Operation timed out for %s', $request->getUri()),
                    new Request('GET', $request->getUri()),
                ),
                BankStatementUnavailable::class,
                'Bank account #10 request failed: Could not connect to the Fio API server. (cURL error 28: Operation timed out for https://fioapi.fio.cz/v1/rest/periods/***/',
            ],
            'server error' => [
                static fn (): Response => new Response(500),
                BankTimeout::class,
                'Bank account #10 request failed: Server returned 500 Internal Error',
            ],
            'client error' => [
                static fn (): Response => new Response(404),
                BankTimeout::class,
                'Bank account #10 request failed: Client error',
            ],
            'too many requests' => [
                static fn (): Response => new Response(409),
                BankTimeLimit::class,
                'Bank account #10 hit API limit',
            ],
        ];
    }

    /**
     * Answers go through the real library, as on production. The token is a part of the request URL, which Guzzle
     * repeats in its messages, so neither the log nor the exception (the cron logs it whole) may contain it.
     *
     * @param callable(RequestInterface): (Response|Exception) $answer
     * @param class-string<Exception>                          $expectedException
     * @param non-empty-string                                 $expectedLog
     *
     * @dataProvider bankFailures
     */
    public function testFailureOfTheBankIsReportedWithoutTheToken(callable $answer, string $expectedException, string $expectedLog): void
    {
        $token = 'SecretFioToken123';
        $downloader = new Downloader($token, new Client(['handler' => HandlerStack::create(new MockHandler([$answer]))]));
        $factory = m::mock(IDownloaderFactory::class);
        $factory->shouldReceive('create')->once()->with($token)->andReturn($downloader);

        $logger = m::mock(LoggerInterface::class);
        $logger->shouldReceive('warning')
            ->once()
            ->withArgs(static function (string $message, array $context = []) use ($expectedLog, $token): bool {
                self::assertStringStartsWith($expectedLog, $message);
                self::assertStringNotContainsString($token, $message);
                self::assertSame([], $context);

                return true;
            });

        $fio = new FioClient($factory, $logger, new BankTransactionKeyGenerator());

        try {
            $fio->getTransactions(ChronosDate::today(), ChronosDate::today(), $this->mockAccount($token));
            self::fail('The failure of the bank was not reported.');
        } catch (BankTimeLimit|BankTimeout $exception) {
            self::assertSame($expectedException, $exception::class);
            self::assertStringNotContainsString($token, $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }

    private function mockAccount(?string $token = 'token'): BankAccount
    {
        return m::mock(BankAccount::class, [
            'getId' => 10,
            'getToken' => $token,
        ]);
    }

    private function buildDownloaderFactory(Downloader $downloader): IDownloaderFactory
    {
        $factory = m::mock(IDownloaderFactory::class);
        $factory->shouldReceive('create')
            ->once()
            ->with('token')
            ->andReturn($downloader);

        return $factory;
    }
}
