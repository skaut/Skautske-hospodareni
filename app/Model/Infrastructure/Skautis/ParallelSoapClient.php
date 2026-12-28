<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use SoapClient;

/**
 * SoapClient sends one request at a time. This one can only build a request without sending it and later process
 * an answer received elsewhere, so the requests may be sent in parallel and SOAP is still handled by PHP itself.
 */
final class ParallelSoapClient extends SoapClient
{
    private bool $isRecording = false;

    private ?SoapRequest $recordedRequest = null;

    private ?string $receivedAnswer = null;

    /** @param mixed[] $arguments arguments of __soapCall() */
    public function createRequest(string $functionName, array $arguments): ?SoapRequest
    {
        $this->isRecording = true;

        try {
            $this->__soapCall($functionName, $arguments);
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

    /** @param string|null ...$others parameters added in newer versions of PHP, the SoapClient of php-vcr has them already */
    public function __doRequest(string $request, string $location, string $action, int $version, bool $oneWay = false, ?string ...$others): ?string
    {
        if ($this->isRecording) {
            $this->recordedRequest = new SoapRequest($request, $location, $action, $version);

            return ''; // SoapClient takes an empty answer as a call without a result
        }

        return $this->receivedAnswer ?? parent::__doRequest($request, $location, $action, $version, $oneWay, ...$others);
    }

    private function takeRecordedRequest(): ?SoapRequest
    {
        $request = $this->recordedRequest;
        $this->recordedRequest = null;

        return $request;
    }
}
