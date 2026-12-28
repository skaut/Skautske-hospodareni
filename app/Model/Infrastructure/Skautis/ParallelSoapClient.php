<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use Closure;
use SoapClient;

/**
 * SoapClient sends one request at a time. This one can only build a request without sending it and later process
 * an answer received elsewhere, so the requests may be sent in parallel and SOAP is still handled by PHP itself.
 *
 * It must not extend SoapClient itself. The search of services and Doctrine load every class of the application, also
 * in the console on the server, where PHP has no soap extension. The child of SoapClient is created only when used.
 */
final class ParallelSoapClient
{
    public readonly SoapClient $client;

    private bool $isRecording = false;

    private ?SoapRequest $recordedRequest = null;

    private ?string $receivedAnswer = null;

    /** @param array<string, mixed> $options */
    public function __construct(string $wsdl, array $options)
    {
        $this->client = new class($wsdl, $options, $this->answer(...)) extends SoapClient {
            /**
             * @param array<string, mixed>          $options
             * @param Closure(SoapRequest): ?string $answer  null sends the request as usual
             */
            public function __construct(string $wsdl, array $options, private Closure $answer)
            {
                parent::__construct($wsdl, $options);
            }

            /** @param string|null ...$others parameters added in newer versions of PHP, the SoapClient of php-vcr has them already */
            public function __doRequest(string $request, string $location, string $action, int $version, bool $oneWay = false, ?string ...$others): ?string
            {
                return ($this->answer)(new SoapRequest($request, $location, $action, $version))
                    ?? parent::__doRequest($request, $location, $action, $version, $oneWay, ...$others);
            }
        };
    }

    /** @param mixed[] $arguments arguments of __soapCall() */
    public function createRequest(string $functionName, array $arguments): ?SoapRequest
    {
        $this->isRecording = true;

        try {
            $this->client->__soapCall($functionName, $arguments);
        } finally {
            $this->isRecording = false;
        }

        return $this->takeRecordedRequest();
    }

    /**
     * Calls made in the callback are answered with the given answer instead of sending a request.
     *
     * @param callable(): mixed $call
     */
    public function withAnswer(string $answer, callable $call): mixed
    {
        $this->receivedAnswer = $answer;

        try {
            return $call();
        } finally {
            $this->receivedAnswer = null;
        }
    }

    private function answer(SoapRequest $request): ?string
    {
        if ($this->isRecording) {
            $this->recordedRequest = $request;

            return ''; // SoapClient takes an empty answer as a call without a result
        }

        return $this->receivedAnswer;
    }

    private function takeRecordedRequest(): ?SoapRequest
    {
        $request = $this->recordedRequest;
        $this->recordedRequest = null;

        return $request;
    }
}
