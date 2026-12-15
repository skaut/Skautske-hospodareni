<?php

declare(strict_types=1);

use App\Environment;

require_once __DIR__.'/../app/Environment.php';

/**
 * Loads test environment variables using the same loader as the application.
 *
 * @return array<string, mixed>
 */
function loadTestEnvironmentConfiguration(): array
{
    Environment::load(dirname(__DIR__), [...getenv(), 'APP_ENV' => 'ci']);

    return Environment::getConfiguration();
}
