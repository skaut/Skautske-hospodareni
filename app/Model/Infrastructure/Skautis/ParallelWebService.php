<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use Psr\Log\LoggerInterface;
use Skautis\Wsdl\PermissionException;
use Skautis\Wsdl\WebService;
use Skautis\Wsdl\WsdlException;

use function count;
use function microtime;
use function round;
use function ucfirst;

/** Web service of the skautIS library that can also make several calls at once. */
final class ParallelWebService extends WebService implements ParallelCalls
{
    private ParallelSoapClient $parallelClient;

    /**
     * The parent constructor is not called, it would only create an ordinary SoapClient.
     *
     * @param array<string, mixed> $soapOptions
     */
    public function __construct(
        string $wsdl,
        array $soapOptions,
        private SoapRequestPool $requests,
        private LoggerInterface $logger,
    ) {
        $this->init = $soapOptions;
        $this->parallelClient = new ParallelSoapClient($wsdl, $soapOptions);
        $this->soapClient = $this->parallelClient->client;
    }

    public function callAll(string $functionName, array $calls): array
    {
        $requests = [];
        foreach ($calls as $key => $arguments) {
            $name = ucfirst($functionName);
            $request = $this->parallelClient->createRequest($name, $this->prepareArgs($name, $arguments));

            if ($request !== null) {
                $requests[$key] = $request;
            }
        }

        $answers = [];
        foreach ($this->send($functionName, $requests) as $key => $answer) {
            try {
                $answers[$key] = $this->parallelClient->withAnswer(
                    $answer,
                    fn (): mixed => $this->call($functionName, $calls[$key]),
                );
            } catch (PermissionException $exception) {
                $answers[$key] = $exception;
            } catch (WsdlException) {
                // The ordinary call made by the caller reports the error.
            }
        }

        return $answers;
    }

    /**
     * Unanswered requests are only sent again one by one, which nobody would notice except for a slow page.
     *
     * @param array<string, SoapRequest> $requests
     *
     * @return array<string, string>
     */
    private function send(string $functionName, array $requests): array
    {
        $startedAt = microtime(true);
        $answers = $this->requests->send($requests);
        $context = [
            'function' => $functionName,
            'calls' => count($requests),
            'answered' => count($answers),
            'milliseconds' => (int) round((microtime(true) - $startedAt) * 1000),
        ];

        if (count($answers) === count($requests)) {
            $this->logger->info('Skautis parallel calls finished.', $context);
        } else {
            $this->logger->warning('Skautis parallel calls were not all answered.', $context);
        }

        return $answers;
    }
}
