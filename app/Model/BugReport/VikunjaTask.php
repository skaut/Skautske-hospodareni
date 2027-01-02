<?php

declare(strict_types=1);

namespace App\Model\BugReport;

final readonly class VikunjaTask
{
    /** @param string $identifier the number shown to people, e.g. "#12" or "HOSP-12"; the URL and the API use the ID */
    public function __construct(
        public int $id,
        public string $identifier,
        public string $url,
    ) {
    }
}
