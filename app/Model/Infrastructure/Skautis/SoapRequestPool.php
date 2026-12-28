<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use Generator;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;

use function in_array;
use function sprintf;
use function str_contains;

use const PHP_VERSION;
use const SOAP_1_2;

/** Sends SOAP requests at the same time, but only a few of them, so that skautIS is not overloaded. */
final class SoapRequestPool
{
    public const CONCURRENCY = 5;

    private const CONNECT_TIMEOUT = 5;
    private const TIMEOUT = 20;

    public function __construct(private ClientInterface $http)
    {
    }

    /**
     * Returns only SOAP answers, including faults. After the first failure no more requests are sent, so an outage
     * of skautIS is not prolonged; the caller sends the unanswered ones in the ordinary way.
     *
     * @param array<string, SoapRequest> $requests
     *
     * @return array<string, string> SOAP answers by the key of the request
     */
    public function send(array $requests): array
    {
        $answers = [];
        $isAvailable = true;

        $pending = static function () use ($requests, &$isAvailable): Generator {
            foreach ($requests as $key => $request) {
                /** @var bool $isAvailable changed by the callbacks below */
                if (! $isAvailable) {
                    return;
                }

                yield $key => self::createHttpRequest($request);
            }
        };

        $pool = new Pool($this->http, $pending(), [
            'concurrency' => self::CONCURRENCY,
            'options' => [
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::DECODE_CONTENT => 'gzip, deflate',
                RequestOptions::CONNECT_TIMEOUT => self::CONNECT_TIMEOUT,
                RequestOptions::TIMEOUT => self::TIMEOUT,
            ],
            'fulfilled' => static function (ResponseInterface $response, string $key) use (&$answers, &$isAvailable): void {
                $body = (string) $response->getBody();

                if ($body === '' || ! self::isSoapAnswer($response)) {
                    $isAvailable = false;

                    return;
                }

                $answers[$key] = $body;
            },
            'rejected' => static function () use (&$isAvailable): void {
                $isAvailable = false;
            },
        ]);
        $pool->promise()->wait();

        return $answers;
    }

    private static function createHttpRequest(SoapRequest $request): Request
    {
        $headers = $request->version === SOAP_1_2
            ? ['Content-Type' => sprintf('application/soap+xml; charset=utf-8; action="%s"', $request->action)]
            : ['Content-Type' => 'text/xml; charset=utf-8', 'SOAPAction' => sprintf('"%s"', $request->action)];

        return new Request('POST', $request->location, $headers + ['User-Agent' => 'PHP-SOAP/'.PHP_VERSION], $request->body);
    }

    /** SkautIS sends a SOAP fault, e.g. missing permission, with the status 500. */
    private static function isSoapAnswer(ResponseInterface $response): bool
    {
        return in_array($response->getStatusCode(), [200, 500], true)
            && str_contains($response->getHeaderLine('Content-Type'), 'xml');
    }
}
