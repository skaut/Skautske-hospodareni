<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use Skautis\Wsdl\WsdlException;

/**
 * Limits the recovery from a skautIS outage for the whole request, shared by all web services.
 *
 * A page makes tens of calls and each could be repeated, so an outage would hold the page for minutes. Once the
 * limit is used up, skautIS counts as unavailable until the end of the request and no more calls are sent.
 */
final class SkautisOutage
{
    private const MAX_RETRIES = 4;
    private const MAX_SECONDS_LOST = 10.0;

    private int $retries = 0;

    private float $secondsLost = 0.0;

    private ?WsdlException $exception = null;

    public function isUnavailable(): bool
    {
        return $this->exception !== null;
    }

    /** @throws WsdlException the failure that ended the recovery */
    public function throwIfUnavailable(): void
    {
        if ($this->exception !== null) {
            throw $this->exception;
        }
    }

    public function markUnavailable(WsdlException $exception): void
    {
        $this->exception = $exception;
    }

    /** Counts a call without an answer and tells whether any call may still be repeated in this request. */
    public function allowsRetryAfter(float $secondsLost): bool
    {
        $this->secondsLost += $secondsLost;

        if ($this->retries >= self::MAX_RETRIES || $this->secondsLost >= self::MAX_SECONDS_LOST) {
            return false;
        }

        ++$this->retries;

        return true;
    }
}
