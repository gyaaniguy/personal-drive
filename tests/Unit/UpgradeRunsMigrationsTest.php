<?php

/*
 * An upgrade keeps the old database (Docker volume, or the same checkout) and
 * starts the new code through docker/entrypoint.sh or setup.sh. Those scripts
 * must apply the migrations the old database has not seen yet, or the new code
 * runs on the old schema: sharing fails and /drive answers 500.
 *
 * The real scripts run here against a throwaway database. Only the commands
 * that need root or the network (chown, sudo, composer, npm) are replaced.
 */

const UPGRADE_MIGRATIONS_ADDED_AFTER = [
    'v1.0' => [
        '2026_01_29_190038_add_2fa_columns.php',
        '2026_08_14_000000_create_favorites_table.php',
        '2026_08_29_130614_create_personal_access_tokens_table.php',
        '2026_09_11_174449_normalize_empty_share_expiry.php',
        '2026_09_25_000000_add_direct_to_shares_table.php',
    ],
    'v2.0' => [
        '2026_09_25_000000_add_direct_to_shares_table.php',
    ],
];

function upgradeRepoPath(string $path = ''): string
{
    return dirname(__DIR__, 2) . ($path === '' ? '' : '/' . $path);
}

function upgradeSandbox(): string
{
    $dir = sys_get_temp_dir() . '/pd-upgrade-' . bin2hex(random_bytes(6));
    mkdir($dir . '/bin', 0777, true);

    file_put_contents($dir . '/.env', "APP_KEY=base64:" . base64_encode(random_bytes(32)) . "\n");
    file_put_contents($dir . '/artisan', "<?php require '" . upgradeRepoPath('artisan') . "';\n");

    foreach (['chown', 'sudo', 'composer', 'npm'] as $command) {
        file_put_contents($dir . '/bin/' . $command, "#!/bin/sh\nexit 0\n");
        chmod($dir . '/bin/' . $command, 0755);
    }

    return $dir;
}

function upgradeRemoveSandbox(string $dir): void
{
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

/**
 * @param  list<string>  $command
 * @return array{0: int, 1: string}
 */
function upgradeRun(string $sandbox, array $command, string $stdin = ''): array
{
    $env = array_merge(getenv(), [
        'PATH' => $sandbox . '/bin:' . getenv('PATH'),
        'APP_ENV' => 'production',
        'APP_CONFIG_CACHE' => $sandbox . '/config.php',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $sandbox . '/database.sqlite',
        'LOG_CHANNEL' => 'stderr',
    ]);

    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $sandbox,
        $env
    );
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

function upgradeDatabase(string $sandbox): PDO
{
    return new PDO('sqlite:' . $sandbox . '/database.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
}

/** Builds the database an install of the given release left behind. */
function upgradeCreateOldDatabase(string $sandbox, string $release): void
{
    $command = [PHP_BINARY, 'artisan', 'migrate', '--force', '--realpath'];
    foreach (glob(upgradeRepoPath('database/migrations/*.php')) as $migration) {
        if (!in_array(basename($migration), UPGRADE_MIGRATIONS_ADDED_AFTER[$release], true)) {
            $command[] = '--path=' . $migration;
        }
    }

    [$exitCode, $output] = upgradeRun($sandbox, $command);
    expect($exitCode)->toBe(0, $output);

    $db = upgradeDatabase($sandbox);
    $db->exec("INSERT INTO users (username, is_admin, password) VALUES ('admin', 1, 'secret-hash')");
    $db->exec("INSERT INTO shares (slug, password, public_path) VALUES ('beforeupgrade', '', 'docs')");
}

function upgradeTableExists(PDO $db, string $table): bool
{
    $statement = $db->prepare("SELECT count(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
    $statement->execute([$table]);

    return (int) $statement->fetchColumn() === 1;
}

function upgradeColumnExists(PDO $db, string $table, string $column): bool
{
    $statement = $db->prepare('SELECT count(*) FROM pragma_table_info(?) WHERE name = ?');
    $statement->execute([$table, $column]);

    return (int) $statement->fetchColumn() === 1;
}

dataset('upgrade paths', [
    'docker entrypoint, from v1.0' => [['bash', upgradeRepoPath('docker/entrypoint.sh'), 'true'], 'v1.0'],
    'docker entrypoint, from v2.0' => [['bash', upgradeRepoPath('docker/entrypoint.sh'), 'true'], 'v2.0'],
    'setup.sh, from v1.0' => [['bash', upgradeRepoPath('setup.sh')], 'v1.0'],
    'setup.sh, from v2.0' => [['bash', upgradeRepoPath('setup.sh')], 'v2.0'],
]);

test('an upgrade brings the old database to the current schema and keeps its data', function (
    array $script,
    string $release
) {
    $sandbox = upgradeSandbox();

    try {
        upgradeCreateOldDatabase($sandbox, $release);
        expect(upgradeColumnExists(upgradeDatabase($sandbox), 'shares', 'direct'))->toBeFalse();

        // setup.sh asks for the owner user and the web server group.
        [$exitCode, $output] = upgradeRun($sandbox, $script, "\n\n");
        expect($exitCode)->toBe(0, $output);

        $db = upgradeDatabase($sandbox);
        expect(upgradeColumnExists($db, 'shares', 'direct'))->toBeTrue('shares.direct is missing after the upgrade');
        expect(upgradeColumnExists($db, 'users', 'google2fa_enabled'))->toBeTrue();
        expect(upgradeTableExists($db, 'favorites'))->toBeTrue();
        expect(upgradeTableExists($db, 'personal_access_tokens'))->toBeTrue();

        expect((int) $db->query('SELECT count(*) FROM migrations')->fetchColumn())
            ->toBe(count(glob(upgradeRepoPath('database/migrations/*.php'))));
        expect($db->query('SELECT username FROM users')->fetchAll(PDO::FETCH_COLUMN))->toBe(['admin']);
        expect($db->query('SELECT slug FROM shares')->fetchAll(PDO::FETCH_COLUMN))->toBe(['beforeupgrade']);
    } finally {
        upgradeRemoveSandbox($sandbox);
    }
})->with('upgrade paths');

test('a first start with no database succeeds and creates no user, so setup stays open', function (array $script) {
    $sandbox = upgradeSandbox();

    try {
        [$exitCode, $output] = upgradeRun($sandbox, $script, "\n\n");
        expect($exitCode)->toBe(0, $output);

        $db = upgradeDatabase($sandbox);
        if (upgradeTableExists($db, 'users')) {
            expect((int) $db->query('SELECT count(*) FROM users')->fetchColumn())->toBe(0);
        }
    } finally {
        upgradeRemoveSandbox($sandbox);
    }
})->with([
    'docker entrypoint' => [['bash', upgradeRepoPath('docker/entrypoint.sh'), 'true']],
    'setup.sh' => [['bash', upgradeRepoPath('setup.sh')]],
]);
