<?php

declare(strict_types=1);

namespace App;

use Codeception\Test\Unit;
use Nette\Utils\FileSystem;
use RuntimeException;

use function getenv;
use function loadTestEnvironmentConfiguration;
use function sys_get_temp_dir;
use function uniqid;

/**
 * Environment čte .env soubory a staví z nich konfiguraci aplikace.
 *
 * Test pracuje s reálnými soubory v temp adresáři. Proměnné prostředí předává loaderu sám, aby hodnoty
 * z kontejneru nepřebily fixture. Po sobě vrací superglobální pole i konfiguraci reálného projektu,
 * protože ostatní testy běží ve stejném procesu.
 */
final class EnvironmentTest extends Unit
{
    /** @var array<mixed> */
    private array $originalEnv = [];

    /** @var array<mixed> */
    private array $originalServer = [];

    private string $workDir;

    protected function _before(): void
    {
        $this->originalEnv = $_ENV;
        $this->originalServer = $_SERVER;

        $this->workDir = sys_get_temp_dir().'/environment-test-'.uniqid();
        FileSystem::createDir($this->workDir);
    }

    protected function _after(): void
    {
        FileSystem::delete($this->workDir);

        $_ENV = $this->originalEnv;
        $_SERVER = $this->originalServer;

        // Vrátí konfiguraci načtenou z reálného projektu, na které závisí ostatní testy.
        loadTestEnvironmentConfiguration();
    }

    public function testConfigurationUsesDefaultsWhenOnlyRequiredVariablesAreSet(): void
    {
        $this->writeEnv('.env', $this->requiredVariables());

        $this->reload();
        $configuration = Environment::getConfiguration();

        self::assertSame('dev', $configuration['appEnv']);
        self::assertSame('http://moje-hospodareni.cz', $configuration['appBaseUrl']);
        self::assertSame('http://gotenberg:3000', $configuration['gotenbergUrl']);
        self::assertNull($configuration['gotenbergUsername']);
        self::assertNull($configuration['gotenbergPassword']);
        self::assertFalse($configuration['sendEmail'], 'v dev se maily neposílají');
        self::assertSame([], $configuration['errorEmails']);
        self::assertSame('dev', $configuration['environmentMode']);
        self::assertFalse($configuration['maintenance']['enabled']);
        self::assertSame([], $configuration['maintenance']['allowedIps']);
        self::assertTrue($configuration['tracyShowBar'], 'v dev je Tracy bar vidět');
        self::assertSame('db.example.com', $configuration['database']['host']);
        self::assertSame($this->workDir.'/app/config/google-credentials.json', $configuration['google']['credentialsPath']);
        self::assertSame('http://moje-hospodareni.cz/google/token', $configuration['google']['redirectUri']);
        self::assertNull($configuration['github']['token']);
        self::assertSame([], $configuration['github']['labels']);
        self::assertSame('12345', $configuration['skautis']['applicationId']);
        self::assertTrue($configuration['skautis']['testMode']);
        self::assertNull($configuration['sentry']['dsn']);
        self::assertSame('dev', $configuration['sentry']['releaseHash']);
        self::assertSame('hospodareni-dev-app-key', $configuration['appKey'], 'vývoj má vlastní klíč');
    }

    public function testProductionEnvironmentFlipsEmailAndTracyDefaults(): void
    {
        $this->writeEnv('.env', $this->requiredVariables()."\nAPP_ENV=prod\n");

        $this->reload();
        $configuration = Environment::getConfiguration();

        self::assertSame('prod', $configuration['appEnv']);
        self::assertTrue($configuration['sendEmail']);
        self::assertSame('prod', $configuration['environmentMode']);
        self::assertFalse($configuration['tracyShowBar']);
        self::assertFalse($configuration['skautis']['testMode']);
        self::assertNull($configuration['appKey'], 'nasazený server musí dostat vlastní klíč');
    }

    public function testEnvironmentSpecificFileOverridesBaseFile(): void
    {
        $this->writeEnv('.env', $this->requiredVariables()."\nAPP_ENV=staging\n");
        $this->writeEnv('.env.staging', "SEND_EMAIL=no\n");
        $this->writeEnv('.env.staging.local', "APP_BASE_URL=https://staging.example.com/\n");

        $this->reload();
        $configuration = Environment::getConfiguration();

        self::assertSame('test', $configuration['environmentMode']);
        self::assertFalse($configuration['sendEmail']);
        self::assertSame('https://staging.example.com', $configuration['appBaseUrl'], 'koncové lomítko se odřezává');
        self::assertSame('https://staging.example.com/google/token', $configuration['google']['redirectUri']);
    }

    public function testCiEnvironmentIgnoresLocalOverrideAndUsesCiCredentials(): void
    {
        $this->writeEnv('.env', $this->requiredVariables()."\nAPP_ENV=ci\n");
        $this->writeEnv('.env.local', "APP_BASE_URL=https://local.example.com\n");

        $this->reload();
        $configuration = Environment::getConfiguration();

        self::assertSame('test', $configuration['environmentMode']);
        self::assertSame('http://moje-hospodareni.cz', $configuration['appBaseUrl']);
        self::assertSame($this->workDir.'/app/config/ci-google-credentials.json', $configuration['google']['credentialsPath']);
    }

    public function testFileSyntaxSupportsCommentsQuotesExportPrefixAndInlineComments(): void
    {
        $this->writeEnv(
            '.env',
            $this->requiredVariables()
            ."# komentář\n"
            ."\n"
            ."export APP_BASE_URL=\"https://beta.example.com\"\n"
            ."MAINTENANCE_STARTED_AT_LABEL='pátek 3. 7.'\n"
            ."GOTENBERG_URL=http://gotenberg:3000 # interní služba\n"
            ."ERROR_EMAILS= admin@example.com , dev@example.com ,\n"
            ."BROKEN_LINE_WITHOUT_SEPARATOR\n"
            ."=chybí jméno\n",
        );

        $this->reload();
        $configuration = Environment::getConfiguration();

        self::assertSame('https://beta.example.com', $configuration['appBaseUrl']);
        self::assertSame('pátek 3. 7.', $configuration['maintenance']['startedAtLabel']);
        self::assertSame('http://gotenberg:3000', $configuration['gotenbergUrl'], 'komentář za hodnotou se odřízne');
        self::assertSame(['admin@example.com', 'dev@example.com'], $configuration['errorEmails']);
    }

    public function testGotenbergCredentialsAreReadTogether(): void
    {
        $this->writeEnv(
            '.env',
            $this->requiredVariables()
            ."GOTENBERG_URL=https://gotenberg.example.test\n"
            ."GOTENBERG_USERNAME=gotenberg\n"
            ."GOTENBERG_PASSWORD=test-password\n",
        );

        $this->reload();
        $configuration = Environment::getConfiguration();

        self::assertSame('https://gotenberg.example.test', $configuration['gotenbergUrl']);
        self::assertSame('gotenberg', $configuration['gotenbergUsername']);
        self::assertSame('test-password', $configuration['gotenbergPassword']);
    }

    public function testIncompleteGotenbergCredentialsFail(): void
    {
        $this->writeEnv('.env', $this->requiredVariables()."GOTENBERG_USERNAME=gotenberg\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('GOTENBERG_USERNAME and GOTENBERG_PASSWORD must be configured together.');

        $this->reload();
    }

    public function testBooleanVariablesAcceptTextualValuesAndFallBackOnGarbage(): void
    {
        $this->writeEnv(
            '.env',
            $this->requiredVariables()
            ."SEND_EMAIL=yes\n"
            ."MAINTENANCE_MODE=ON\n"
            ."TRACY_SHOW_BAR=rozhodně\n"
            ."APP_MAINTENANCE_BYPASS=1\n"
            ."MAINTENANCE_ALLOWED_IPS=10.0.0.1,10.0.0.2\n",
        );

        $this->reload();
        $configuration = Environment::getConfiguration();

        self::assertTrue($configuration['sendEmail']);
        self::assertTrue($configuration['maintenance']['enabled']);
        self::assertTrue($configuration['maintenance']['debugBypass']);
        self::assertTrue($configuration['tracyShowBar'], 'nesmyslná hodnota padá na default, bypass ho pak zapne');
        self::assertSame(['10.0.0.1', '10.0.0.2'], $configuration['maintenance']['allowedIps']);
    }

    public function testUnknownEnvironmentFallsBackToTestMode(): void
    {
        $this->writeEnv('.env', $this->requiredVariables()."APP_ENV=fialová\n");

        $this->reload();

        self::assertSame('test', Environment::getConfiguration()['environmentMode']);
    }

    public function testAbsoluteGoogleCredentialsPathIsKeptAsIs(): void
    {
        $this->writeEnv('.env', $this->requiredVariables()."GOOGLE_CREDENTIALS_FILE=/etc/secrets/google.json\n");

        $this->reload();

        self::assertSame('/etc/secrets/google.json', Environment::getConfiguration()['google']['credentialsPath']);
    }

    public function testMissingRequiredVariableFailsWithItsName(): void
    {
        $this->writeEnv('.env', "DB_HOST=db.example.com\nDB_USER=user\nDB_PASSWORD=secret\nDB_NAME=db\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing required environment variable APPLICATION_ID.');

        $this->reload();
    }

    public function testRepeatedLoadOfTheSameProjectIsNoOp(): void
    {
        $this->writeEnv('.env', $this->requiredVariables()."APP_BASE_URL=https://first.example.com\n");
        $this->reload();

        $this->writeEnv('.env', $this->requiredVariables()."APP_BASE_URL=https://second.example.com\n");
        Environment::load($this->workDir, []);

        self::assertSame('https://first.example.com', Environment::getConfiguration()['appBaseUrl']);
    }

    public function testEnvironmentVariablesTakePrecedenceOverFiles(): void
    {
        $this->writeEnv('.env', $this->requiredVariables()."APP_ENV=prod\nAPP_BASE_URL=https://file.example.com\n");

        Environment::reload($this->workDir, ['APP_ENV' => 'beta', 'APP_BASE_URL' => 'https://env.example.com']);
        $configuration = Environment::getConfiguration();

        self::assertSame('beta', $configuration['appEnv']);
        self::assertSame('https://env.example.com', $configuration['appBaseUrl']);
    }

    public function testLoadedVariablesAreReadWithoutChangingProcessEnvironment(): void
    {
        $this->writeEnv('.env', $this->requiredVariables()."ENVIRONMENT_TEST_TOKEN=abc\n");

        $this->reload();

        self::assertSame('abc', Environment::get('ENVIRONMENT_TEST_TOKEN'));
        self::assertNull(Environment::get('ENVIRONMENT_TEST_MISSING'));
        self::assertFalse(getenv('ENVIRONMENT_TEST_TOKEN'), 'servery mají putenv() zakázané');
    }

    public function testMaintenanceBypassVariablesOverrideFiles(): void
    {
        $this->writeEnv('.env', $this->requiredVariables()."APP_ENV=prod\nTRACY_SHOW_BAR=false\n");

        Environment::reload($this->workDir, MaintenanceMode::DEBUG_BYPASS_VARIABLES);
        $configuration = Environment::getConfiguration();

        self::assertTrue($configuration['maintenance']['debugBypass']);
        self::assertTrue($configuration['tracyShowBar']);
    }

    /**
     * Bez proměnných prostředí: hodnoty z kontejneru, např. APP_ENV=ci, by jinak přebily fixture.
     */
    private function reload(): void
    {
        Environment::reload($this->workDir, []);
    }

    private function requiredVariables(): string
    {
        return "DB_HOST=db.example.com\nDB_USER=user\nDB_PASSWORD=secret\nDB_NAME=db\nAPPLICATION_ID=12345\n";
    }

    private function writeEnv(string $name, string $contents): void
    {
        FileSystem::write($this->workDir.'/'.$name, $contents);
    }
}
