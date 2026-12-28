<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use App\Model\Skautis\SkautisErrors;
use LogicException;
use Psr\Log\LoggerInterface;
use Skautis\Wsdl\AuthenticationException;
use Skautis\Wsdl\PermissionException;
use Skautis\Wsdl\WebServiceInterface;
use Skautis\Wsdl\WsdlException;

use function microtime;
use function round;
use function stripos;
use function usleep;

/**
 * Repeats a call skautIS did not answer. The attempts are limited for one call here and for the whole request by
 * SkautisOutage; then the call fails and the request ends with it.
 */
final class RetryingWebService implements WebServiceInterface, ParallelCalls
{
    private const MAX_ATTEMPTS = 3;
    private const RETRY_DELAY_MICROSECONDS = 250_000;

    public function __construct(
        private WebServiceInterface $inner,
        private SkautisOutage $outage,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string  $functionName
     * @param mixed[] $arguments
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
     */
    public function call($functionName, array $arguments = []): mixed
    {
        return $this->runWithRetry($functionName, fn (): mixed => $this->inner->call($functionName, $arguments));
    }

    /**
     * @param string  $functionName
     * @param mixed[] $arguments
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
     */
    public function __call($functionName, $arguments): mixed
    {
        return $this->runWithRetry($functionName, fn (): mixed => $this->inner->__call($functionName, $arguments));
    }

    /** Not repeated here: the caller makes the missing calls again one by one and these are repeated above. */
    public function callAll(string $functionName, array $calls): array
    {
        if (! $this->inner instanceof ParallelCalls || $this->outage->isUnavailable()) {
            return [];
        }

        return $this->inner->callAll($functionName, $calls);
    }

    /**
     * @param string $eventName
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
     */
    public function subscribe($eventName, callable $callback): void
    {
        $this->inner->subscribe($eventName, $callback);
    }

    /** @param callable(): mixed $callback */
    private function runWithRetry(string $functionName, callable $callback): mixed
    {
        $this->outage->throwIfUnavailable();

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; ++$attempt) {
            $startedAt = microtime(true);

            try {
                return $callback();
            } catch (AuthenticationException|PermissionException $exception) {
                throw $exception;
            } catch (WsdlException $exception) {
                if (! SkautisErrors::isNoAnswer($exception)) {
                    throw $exception; // skautIS works, it only refused this call
                }

                $secondsLost = microtime(true) - $startedAt;
                $isRepeated = $this->isRetryable($functionName, $exception)
                    && $attempt < self::MAX_ATTEMPTS
                    && $this->outage->allowsRetryAfter($secondsLost);

                $this->logger->warning('Skautis did not answer a call.', [
                    'function' => $functionName,
                    'error' => $exception->getMessage(),
                    'attempt' => $attempt,
                    'repeated' => $isRepeated,
                    'milliseconds' => (int) round($secondsLost * 1000),
                ]);

                if (! $isRepeated) {
                    $this->outage->markUnavailable($exception);

                    throw $exception;
                }

                usleep(self::RETRY_DELAY_MICROSECONDS * $attempt);
            }
        }

        throw new LogicException('Retry loop ended unexpectedly.');
    }

    /**
     * A request that skautIS did not process can always be sent again. When only its answer got lost, skautIS
     * may have processed it: reads and updates can be repeated, a repeated insert could create a duplicate.
     */
    private function isRetryable(string $functionName, WsdlException $exception): bool
    {
        return SkautisErrors::isNotProcessed($exception) || stripos($functionName, 'Insert') === false;
    }
}
