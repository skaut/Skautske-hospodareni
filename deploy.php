<?php

namespace Deployer;

require_once 'contrib/rsync.php';
require_once 'recipe/common.php';

// === Release pojmenování ===
$short = substr(getenv('GITHUB_SHA') ?: (getenv('CI_COMMIT_SHA') ?: (getenv('COMMIT_SHA') ?: '')), 0, 8);
$stamp = date('Ymd-His');
$hash  = getenv('BUILD_HASH') ?: ($short ? "$stamp-$short" : $stamp);
$hash  = preg_replace('~[^A-Za-z0-9._-]~', '', $hash);

set('application', 'skautske-hospodareni');
set('keep_releases', 2);
set('build_hash', $hash);
set('release_name', fn () => get('build_hash'));
set('web_root_symlink', '{{deploy_path}}/www');

// === SSH ===
set('ssh_multiplexing', false);
//set('bin/ssh', 'ssh -o IdentitiesOnly=yes -o PreferredAuthentications=publickey -o PubkeyAuthentication=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=/root/.ssh/known_hosts');

// === Shared / writable dirs ===
set('shared_dirs', ['log']);
set('shared_files', ['.env.local', 'app/config/google-credentials.json']);

// === Rsync ===
set('rsync_src', __DIR__ . '/');
set('rsync_dest', '{{release_path}}');
set('rsync', static function () {
    return [
        'exclude' => [
            '.git',
            '.github',
            '.idea',
            '.docs',
            '/tests/',
            '/temp/',
            'node_modules/',
            'code-quality/',
            'workdir.tar.gz',
            '/log/',
            '/uploads/',
            '.env.local',
            '.env.*.local',
            'app/config/config.*.local.neon',
            'app/config/google-credentials.json',
        ],
        'exclude-file'  => false,
        'include'       => [],
        'include-file'  => false,
        'filter'        => [],
        'filter-file'   => false,
        'filter-perdir' => false,
        'flags'         => 'rz',
        'options'       => ['delete'],
        'timeout'       => 1800,
    ];
});

function requiredEnv(string $name): string
{
    $value = getenv($name);
    if ($value === false ) {
        throw new \RuntimeException(sprintf('Missing required deploy variable "%s".', $name));
    }
    if ($value === '') {
        throw new \RuntimeException(sprintf('Empty required deploy variable "%s".', $name));
    }
    return $value;
}

function optionalEnv(string $name): ?string
{
    $value = getenv($name);

    if ($value === false || $value === '') {
        return null;
    }

    return $value;
}

function buildDotenvContent(array $values): string
{
    $lines = [];

    foreach ($values as $name => $value) {
        $escaped = str_replace(["\\", "\n", "\r", "\""], ["\\\\", "\\n", '', "\\\""], $value);
        $lines[] = sprintf('%s="%s"', $name, $escaped);
    }

    return implode(PHP_EOL, $lines).PHP_EOL;
}

task('build:runtime_files', function () {
    $runtimeDir = __DIR__.'/.deployment';
    $appEnv = requiredEnv('APP_ENV');

    if (! is_dir($runtimeDir) && ! mkdir($runtimeDir, 0777, true) && ! is_dir($runtimeDir)) {
        throw new \RuntimeException(sprintf('Unable to create runtime directory "%s".', $runtimeDir));
    }

    $values = [
        'APP_ENV' => $appEnv,
        'APP_BASE_URL' => requiredEnv('APP_BASE_URL'),
        'APPLICATION_ID' => requiredEnv('APPLICATION_ID'),
        'SEND_EMAIL' => requiredEnv('SEND_EMAIL'),
        'ERROR_EMAILS' => optionalEnv('ERROR_EMAILS') ?? '',
        'MAINTENANCE_MODE' => optionalEnv('MAINTENANCE_MODE') ?? 'false',
        'MAINTENANCE_ALLOWED_IPS' => optionalEnv('MAINTENANCE_ALLOWED_IPS') ?? '',
        'MAINTENANCE_STARTED_AT_LABEL' => optionalEnv('MAINTENANCE_STARTED_AT_LABEL') ?? 'čtvrtek 2. 7. 2026 od 20:00',
        'MAINTENANCE_STARTED_AT_DATETIME' => optionalEnv('MAINTENANCE_STARTED_AT_DATETIME') ?? '2026-07-02T20:00:00+02:00',
        'MAINTENANCE_ENDS_AT_LABEL' => optionalEnv('MAINTENANCE_ENDS_AT_LABEL') ?? 'nejpozději do 7. 7. 2026',
        'MAINTENANCE_ENDS_AT_DATETIME' => optionalEnv('MAINTENANCE_ENDS_AT_DATETIME') ?? '2026-07-07T23:59:59+02:00',
        'TRACY_SHOW_BAR' => optionalEnv('TRACY_SHOW_BAR') ?? ($appEnv === 'dev' ? 'true' : 'false'),
        'DB_HOST' => requiredEnv('DB_HOST'),
        'DB_NAME' => requiredEnv('DB_NAME'),
        'DB_USER' => requiredEnv('DB_USER'),
        'DB_PASSWORD' => requiredEnv('DB_PASSWORD'),
        'GOTENBERG_URL' => requiredEnv('GOTENBERG_URL'),
        'GOTENBERG_USERNAME' => requiredEnv('GOTENBERG_USERNAME'),
        'GOTENBERG_PASSWORD' => requiredEnv('GOTENBERG_PASSWORD'),
        'GOOGLE_CREDENTIALS_FILE' => optionalEnv('GOOGLE_CREDENTIALS_FILE') ?? 'google-credentials.json',
        'GOOGLE_REDIRECT_URI' => optionalEnv('GOOGLE_REDIRECT_URI') ?? rtrim(requiredEnv('APP_BASE_URL'), '/').'/google/token',
        'APP_RELEASE_HASH' => optionalEnv('APP_RELEASE_HASH') ?? get('build_hash'),
        'SKAUTIS_TEST_MODE' => optionalEnv('SKAUTIS_TEST_MODE') ?? ($appEnv === 'prod' ? 'false' : 'true'),
    ];

    foreach (['SENTRY_DSN', 'VIKUNJA_TOKEN'] as $name) {
        $value = optionalEnv($name);
        if ($value !== null) {
            $values[$name] = $value;
        }
    }

    $githubIssuesToken = optionalEnv('GITHUB_ISSUES_TOKEN') ?? optionalEnv('GH_ISSUES_TOKEN');
    if ($githubIssuesToken !== null) {
        $values['GITHUB_ISSUES_TOKEN'] = $githubIssuesToken;
    }

    $dbFixTokenSha256 = optionalEnv('DB_FIX_TOKEN_SHA256');
    if ($dbFixTokenSha256 !== null) {
        $values['DB_FIX_TOKEN_SHA256'] = $dbFixTokenSha256;
    }

    // www/cron.php compares the hash of the token sent by the external cron server.
    $cronTokenSha256 = optionalEnv('CRON_TOKEN_SHA256');
    if ($cronTokenSha256 !== null) {
        $values['CRON_TOKEN_SHA256'] = $cronTokenSha256;
    }

    // Secret key of the application, e.g. for the keyed hashes; without it the logins are not recorded.
    $appKey = optionalEnv('APP_KEY');
    if ($appKey !== null) {
        $values['APP_KEY'] = $appKey;
    }

    file_put_contents($runtimeDir.'/.env.local', buildDotenvContent($values));
    file_put_contents($runtimeDir.'/google-credentials.json', requiredEnv('GOOGLE_CREDENTIALS'));

    writeln('<info>Runtime files prepared.</info>');
})->desc('Prepare shared runtime files');

task('deploy:runtime_files', function () {
    $runtimeDir = __DIR__.'/.deployment';

    run('mkdir -p {{deploy_path}}/shared/app/config');
    run('if [ -d {{deploy_path}}/shared/.env.local ] && [ ! -L {{deploy_path}}/shared/.env.local ]; then mv {{deploy_path}}/shared/.env.local {{deploy_path}}/shared/.env.local.directory-backup-$(date +%Y%m%d%H%M%S); fi');
    run('if [ -d {{deploy_path}}/shared/app/config/google-credentials.json ] && [ ! -L {{deploy_path}}/shared/app/config/google-credentials.json ]; then mv {{deploy_path}}/shared/app/config/google-credentials.json {{deploy_path}}/shared/app/config/google-credentials.json.directory-backup-$(date +%Y%m%d%H%M%S); fi');
    upload($runtimeDir.'/.env.local', '{{deploy_path}}/shared/.env.local');
    upload($runtimeDir.'/google-credentials.json', '{{deploy_path}}/shared/app/config/google-credentials.json');
    run('test -f {{deploy_path}}/shared/.env.local');
    run('test -f {{deploy_path}}/shared/app/config/google-credentials.json');
})->desc('Upload shared runtime files');

desc('Move the legacy root log directory to Deployer shared storage');
task('deploy:migrate_legacy_log_dir', function () {
    run(<<<'BASH'
if [ -d {{deploy_path}}/log ] && [ ! -L {{deploy_path}}/log ]; then
    if [ -d {{deploy_path}}/shared/log ] && [ -n "$(find {{deploy_path}}/shared/log -mindepth 1 -maxdepth 1 -print -quit)" ]; then
        echo 'Both legacy and shared log directories contain data. Resolve the conflict before deploying.' >&2
        exit 1
    fi

    rmdir {{deploy_path}}/shared/log 2>/dev/null || true
    mv {{deploy_path}}/log {{deploy_path}}/shared/log
fi

mkdir -p {{deploy_path}}/shared/log
chmod 0775 {{deploy_path}}/shared/log
BASH);
});

desc('Delete log files older than 90 days');
task('deploy:prune_logs', function () {
    run('find {{deploy_path}}/shared/log -type f -mtime +89 -delete');
});

// --- úkol: vytvoř kořenovou sdílenou složku uploads a symlink v release ---
desc('Symlink root-level uploads into the release and update /www');
task('custom:shared_symlinks', function () {
    // zajisti existenci kořenové složky
    run('mkdir -p {{deploy_path}}/uploads');
    run('chmod 0775 {{deploy_path}}/uploads');

    // ukliď v release, ať ln nepadá, a vytvoř symlink jako ve skriptu
    run('rm -rf {{release_path}}/uploads');
    run('ln -sfn {{deploy_path}}/uploads {{release_path}}/uploads');
    run('test -L {{release_path}}/log');
    run('test -L {{release_path}}/uploads');
    run('test "$(readlink -f {{release_path}}/log)" = "$(readlink -f {{deploy_path}}/shared/log)"');
    run('test -w {{deploy_path}}/shared/log');

    // symlink web rootu mimo releases (idempotentně, přepíše existující)
    run('ln -sfn {{release_path}}/www {{web_root_symlink}}');
});

desc('Verify that published web root serves the new release');
task('deploy:verify_release', function () {
    $buildHash = get('build_hash');
    $checkFile = '.deploy-check-'.$buildHash.'.php';
    $expectedResponse = 'deploy-ok:'.$buildHash;
    $appBaseUrl = rtrim(requiredEnv('APP_BASE_URL'), '/');
    $checkUrl = $appBaseUrl.'/'.$checkFile;
    $remoteCheckFile = '{{release_path}}/www/'.escapeshellarg($checkFile);
    $phpCheck = sprintf(
        "<?php if (function_exists('opcache_reset')) { @opcache_reset(); } header('Content-Type: text/plain'); echo %s;\n",
        var_export($expectedResponse, true),
    );

    $webRootTarget = test('test "$(readlink -f {{web_root_symlink}})" = "$(readlink -f {{release_path}}/www)"');
    if (! $webRootTarget) {
        warning('Published web root does not point to the new release path.');
    }

    try {
        run(sprintf('printf %s > %s', escapeshellarg($phpCheck), $remoteCheckFile));
    } catch (\Throwable $e) {
        warning('Unable to create deploy verification file: '.$e->getMessage());

        return;
    }

    try {
        $actualResponse = runLocally(sprintf(
            'curl --fail --silent --show-error --max-time 20 %s',
            escapeshellarg($checkUrl),
        ));

        if ($actualResponse !== $expectedResponse) {
            warning(sprintf(
                'Deploy verification returned "%s", expected "%s". The web server may still serve an older release.',
                $actualResponse,
                $expectedResponse,
            ));
        }
    } catch (\Throwable $e) {
        warning('Deploy verification request failed: '.$e->getMessage());
    } finally {
        run('rm -f '.$remoteCheckFile);
    }
});


// === Helper pro definici hostů z env ===
function addEnvHost(string $name, array $defaults): void {
    $prefix = strtoupper($name);

    $hostname   = getenv("HOST") ?: $defaults['host'];
    $user       = getenv("SSH_USERNAME") ?: $defaults['user'];
    $port       = (int) getenv("PORT") ?: $defaults['port'];
    $deployPath = getenv("ROOT_DIR") ?: $defaults['path'];

    host($name)
        ->setSshArguments(['-o UserKnownHostsFile=/dev/null', '-o StrictHostKeyChecking=no'])
        ->setHostname($hostname)
        ->set('remote_user', $user)
        ->setPort($port)
        ->set('deploy_path', $deployPath)
        ->set('bin/php', '/usr/bin/php8.3');
}

// === Definice prostředí ===
$defaults = [
    'host' => 'www.skauting.cz',
    'user' => 'vu011961',
    'port' => 11961,
    'path' => '/home/vu011961',
];

addEnvHost('beta', $defaults);
addEnvHost('test', $defaults);
addEnvHost('production', $defaults);

// === App příkazy ===
desc('Generate Doctrine proxies (remote)');
task('app:proxies', function () {
    run('cd {{release_path}} && {{bin/php}} bin/console orm:generate-proxies');
});

desc('Run DB migrations (remote)');
task('app:migrate', function () {
    run('cd {{release_path}} && {{bin/php}} bin/console migrations:migrate --no-interaction');
});

desc('Run DB fix endpoint via HTTP');
task('app:db_fix', function () {
    $appBaseUrl = rtrim(requiredEnv('APP_BASE_URL'), '/');
    $dbFixTokenSha256 = requiredEnv('DB_FIX_TOKEN_SHA256');
    $dbFixUrl = sprintf('%s/db_fix.php?token=%s', $appBaseUrl, rawurlencode($dbFixTokenSha256));

    runLocally(sprintf('curl --fail --silent --show-error %s', escapeshellarg($dbFixUrl)));
});

desc('Disable db fix script in current release');
task('app:disable_db_fix', function () {
    run('rm -f {{release_path}}/www/db_fix.php');
});

desc('Run DB migrations (remote)');
task('deploy:ssh_warmup', function () {
    $h = currentHost()->connectionString();
    runLocally("ssh -p 28 -o UserKnownHostsFile=/dev/null -o StrictHostKeyChecking=no $h echo");
});




// === Deploy pipeline ===
desc('Deploy via tar');
task('deploy', [
  //  'deploy:ssh_warmup',
    'deploy:info',
    'deploy:setup',
    'build:runtime_files',
    'deploy:lock',
    'deploy:release',
    'rsync',
    'deploy:runtime_files',
    'deploy:migrate_legacy_log_dir',
    'deploy:shared',
    'deploy:prune_logs',
    'custom:shared_symlinks',
    'app:proxies',
    //'app:migrate', -- nelze na lebedě
    'deploy:publish',
    'deploy:verify_release',
    'app:db_fix', //lebeda...
    'app:disable_db_fix',
]);

after('deploy:failed', 'deploy:unlock');
