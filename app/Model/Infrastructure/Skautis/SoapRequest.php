<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

final class SoapRequest
{
    public function __construct(
        public readonly string $body,
        public readonly string $location,
        public readonly string $action,
        public readonly int $version,
    ) {
    }
}
