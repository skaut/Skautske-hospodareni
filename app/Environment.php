<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

use function array_fill_keys;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function explode;
use function file_get_contents;
use function getenv;
use function in_array;
use function is_file;
use function preg_match;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strpos;
use function strtolower;
use function substr;
use function trim;

final class Environment
{
    private static bool $loaded = false;

    private static ?string $projectDir = null;

    /** @var array<string, string> */
    private static array $variables = [];

    /** @var array<string, mixed>|null */
    private static ?array $configuration = null;

    /**
     * @param array<string, string>|null $environment variables that take precedence over the .env files,
     *                                                the process environment by default
     */
    public static function load(string $projectDir, ?array $environment = null): void
    {
        if (self::$loaded && self::$projectDir === $projectDir) {
            return;
        }

        self::$projectDir = $projectDir;
        self::$variables = $environment ?? getenv();

        $protectedVariables = array_fill_keys(array_keys(self::$variables), true);

        self::loadFile($projectDir.'/.env', $protectedVariables);

        if (self::getString('APP_ENV', 'dev') !== 'ci') {
            self::loadFile($projectDir.'/.env.local', $protectedVariables);
        }

        $appEnv = self::getString('APP_ENV', 'dev');
        self::loadFile($projectDir.'/.env.'.$appEnv, $protectedVariables);
        self::loadFile($projectDir.'/.env.'.$appEnv.'.local', $protectedVariables);

        self::setVariable('APP_ENV', self::getString('APP_ENV', 'dev'));
        self::$configuration = self::buildConfiguration($projectDir);
        self::$loaded = true;
    }

    /**
     * @param array<string, string>|null $environment variables that take precedence over the .env files,
     *                                                the process environment by default
     */
    public static function reload(string $projectDir, ?array $environment = null): void
    {
        self::$loaded = false;
        self::$configuration = null;

        self::load($projectDir, $environment);
    }

    /**
     * Returns the variable from the environment or the .env files, null when it is missing or empty.
     */
    public static function get(string $name): ?string
    {
        if (! self::$loaded) {
            throw new RuntimeException('Environment has not been loaded yet.');
        }

        return self::getNullableString($name);
    }

    /** @return array<string, mixed> */
    public static function getConfiguration(): array
    {
        if (! self::$loaded || self::$configuration === null) {
            throw new RuntimeException('Environment has not been loaded yet.');
        }

        return self::$configuration;
    }

    /**
     * @param array<string, bool> $protectedVariables
     */
    private static function loadFile(string $path, array $protectedVariables): void
    {
        if (! is_file($path)) {
            return;
        }

        $variables = self::parseFile((string) file_get_contents($path));

        foreach ($variables as $name => $value) {
            if (array_key_exists($name, $protectedVariables)) {
                continue;
            }

            self::setVariable($name, $value);
        }
    }

    /** @return array<string, string> */
    private static function parseFile(string $contents): array
    {
        $variables = [];

        foreach (explode("\n", str_replace("\r\n", "\n", $contents)) as $line) {
            $trimmedLine = trim($line);

            if ($trimmedLine === '' || str_starts_with($trimmedLine, '#')) {
                continue;
            }

            if (str_starts_with($trimmedLine, 'export ')) {
                $trimmedLine = trim(substr($trimmedLine, 7));
            }

            $separatorPosition = strpos($trimmedLine, '=');
            if ($separatorPosition === false) {
                continue;
            }

            $name = trim(substr($trimmedLine, 0, $separatorPosition));
            $value = trim(substr($trimmedLine, $separatorPosition + 1));

            if ($name === '') {
                continue;
            }

            $variables[$name] = self::normalizeValue($value);
        }

        return $variables;
    }

    private static function normalizeValue(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (
            (str_starts_with($value, '"') && str_ends_with($value, '"'))
            || (str_starts_with($value, '\'') && str_ends_with($value, '\''))
        ) {
            $quote = $value[0];
            $unquotedValue = substr($value, 1, -1);

            if ($quote === '"') {
                return str_replace(['\\"', '\\n', '\\r', '\\t', '\\\\'], ['"', "\n", "\r", "\t", '\\'], $unquotedValue);
            }

            return str_replace(['\\\'', '\\\\'], ['\'', '\\'], $unquotedValue);
        }

        if (str_contains($value, ' #')) {
            $value = trim((string) strtok($value, '#'));
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private static function buildConfiguration(string $projectDir): array
    {
        $appEnv = self::getString('APP_ENV', 'dev');
        $baseUrl = rtrim(self::getString('APP_BASE_URL', 'http://moje-hospodareni.cz'), '/');
        $googleCredentialsFile = self::getString(
            'GOOGLE_CREDENTIALS_FILE',
            $appEnv === 'ci' ? 'ci-google-credentials.json' : 'google-credentials.json',
        );
        $gotenbergUsername = self::getNullableString('GOTENBERG_USERNAME');
        $gotenbergPassword = self::getNullableString('GOTENBERG_PASSWORD');

        if (($gotenbergUsername === null) !== ($gotenbergPassword === null)) {
            throw new RuntimeException('GOTENBERG_USERNAME and GOTENBERG_PASSWORD must be configured together.');
        }

        return [
            'appEnv' => $appEnv,
            'appBaseUrl' => $baseUrl,
            'gotenbergUrl' => self::getString('GOTENBERG_URL', 'http://gotenberg:3000'),
            'gotenbergUsername' => $gotenbergUsername,
            'gotenbergPassword' => $gotenbergPassword,
            'sendEmail' => self::getBool('SEND_EMAIL', $appEnv !== 'dev'),
            'errorEmails' => self::getList('ERROR_EMAILS'),
            'environmentMode' => EnvironmentMode::fromAppEnv($appEnv)->value,
            'maintenance' => [
                'enabled' => self::getBool('MAINTENANCE_MODE', false),
                'allowedIps' => self::getList('MAINTENANCE_ALLOWED_IPS'),
                'startedAtLabel' => self::getString('MAINTENANCE_STARTED_AT_LABEL', 'čtvrtek 2. 7. 2026 od 20:00'),
                'startedAtDatetime' => self::getString('MAINTENANCE_STARTED_AT_DATETIME', '2026-07-02T20:00:00+02:00'),
                'endsAtLabel' => self::getString('MAINTENANCE_ENDS_AT_LABEL', 'nejpozději do 7. 7. 2026'),
                'endsAtDatetime' => self::getString('MAINTENANCE_ENDS_AT_DATETIME', '2026-07-07T23:59:59+02:00'),
                'debugBypass' => self::getBool('APP_MAINTENANCE_BYPASS', false),
            ],
            'tracyShowBar' => self::getBool('TRACY_SHOW_BAR', $appEnv === 'dev') || self::getBool('APP_MAINTENANCE_BYPASS', false),
            'database' => [
                'host' => self::requireString('DB_HOST'),
                'user' => self::requireString('DB_USER'),
                'password' => self::requireString('DB_PASSWORD'),
                'name' => self::requireString('DB_NAME'),
            ],
            'google' => [
                'credentialsPath' => self::resolvePath($projectDir, $googleCredentialsFile),
                'redirectUri' => self::getString('GOOGLE_REDIRECT_URI', $baseUrl.'/google/token'),
            ],
            'github' => [
                'token' => self::getNullableString('GITHUB_ISSUES_TOKEN'),
                'owner' => self::getNullableString('GITHUB_ISSUES_OWNER'),
                'repository' => self::getNullableString('GITHUB_ISSUES_REPOSITORY'),
                'labels' => self::getList('GITHUB_ISSUES_LABELS'),
            ],
            'vikunja' => [
                'url' => self::getNullableString('VIKUNJA_URL'),
                'token' => self::getNullableString('VIKUNJA_TOKEN'),
                'projectId' => self::getNullableString('VIKUNJA_PROJECT_ID'),
                'labelIds' => self::getList('VIKUNJA_LABEL_IDS'),
            ],
            'skautis' => [
                'applicationId' => self::requireString('APPLICATION_ID'),
                'testMode' => self::getBool('SKAUTIS_TEST_MODE', $appEnv !== 'prod'),
            ],
            // Secret key of the application, e.g. for the keyed hashes. Deployed servers get their own, see deploy.php.
            'appKey' => self::getNullableString('APP_KEY')
                ?? (in_array($appEnv, ['dev', 'test', 'ci'], true) ? 'hospodareni-'.$appEnv.'-app-key' : null),
            'sentry' => [
                'dsn' => self::getNullableString('SENTRY_DSN'),
                'releaseHash' => self::getString('APP_RELEASE_HASH', 'dev'),
            ],
        ];
    }

    private static function resolvePath(string $projectDir, string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1) {
            return $path;
        }

        return $projectDir.'/app/config/'.$path;
    }

    private static function requireString(string $name): string
    {
        $value = self::getNullableString($name);

        if ($value === null) {
            throw new RuntimeException('Missing required environment variable '.$name.'.');
        }

        return $value;
    }

    private static function getString(string $name, string $default = ''): string
    {
        return self::getNullableString($name) ?? $default;
    }

    private static function getNullableString(string $name): ?string
    {
        $value = self::$variables[$name] ?? '';

        return $value === '' ? null : $value;
    }

    private static function getBool(string $name, bool $default = false): bool
    {
        $value = self::getNullableString($name);

        if ($value === null) {
            return $default;
        }

        $normalized = strtolower($value);

        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }

        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return $default;
    }

    /** @return string[] */
    private static function getList(string $name): array
    {
        $value = self::getNullableString($name);
        if ($value === null) {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }

    private static function setVariable(string $name, string $value): void
    {
        self::$variables[$name] = $value;
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
