<?php

/*
 * The Docker data folder is a host folder the user mounts. On shares such as
 * NFS (root_squash) or CIFS, root may not change owners there, so the chown in
 * docker/entrypoint.sh fails. That must not stop the container: the app only
 * needs the folder to be writable.
 *
 * The real entrypoint runs here against a throwaway database. chown is replaced
 * by a stand-in that fails for the data folder the way such a share does.
 */

const CHOWN_DATA_FOLDER = '/var/www/html/personal-drive-storage-folder';

function chownRepoPath(string $path): string
{
    return dirname(__DIR__, 2) . '/' . $path;
}

/** @param  bool  $dataFolderDeniesChown  true: chown on the data folder fails with EPERM */
function chownSandbox(bool $dataFolderDeniesChown): string
{
    $dir = sys_get_temp_dir() . '/pd-chown-' . bin2hex(random_bytes(6));
    mkdir($dir . '/bin', 0777, true);

    file_put_contents($dir . '/.env', "APP_KEY=base64:" . base64_encode(random_bytes(32)) . "\n");
    file_put_contents($dir . '/artisan', "<?php require '" . chownRepoPath('artisan') . "';\n");

    $chown = "#!/bin/sh\necho \"$*\" >> '" . $dir . "/chown.log'\n";
    if ($dataFolderDeniesChown) {
        $chown .= "for arg in \"$@\"; do\n"
            . "    if [ \"\$arg\" = '" . CHOWN_DATA_FOLDER . "' ]; then\n"
            . "        echo \"chown: changing ownership of '\$arg': Operation not permitted\" >&2\n"
            . "        exit 1\n"
            . "    fi\n"
            . "done\n";
    }
    file_put_contents($dir . '/bin/chown', $chown . "exit 0\n");
    chmod($dir . '/bin/chown', 0755);

    return $dir;
}

function chownRemoveSandbox(string $dir): void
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
 * Runs the entrypoint with a main command that leaves a marker file, as Apache would start.
 *
 * @return array{0: int, 1: string}
 */
function chownRunEntrypoint(string $sandbox): array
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
        ['bash', chownRepoPath('docker/entrypoint.sh'), 'touch', $sandbox . '/main-command-started'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        $sandbox,
        $env
    );
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

test('the container still starts when root may not chown the data folder', function () {
    $sandbox = chownSandbox(dataFolderDeniesChown: true);

    try {
        [$exitCode, $output] = chownRunEntrypoint($sandbox);

        expect($exitCode)->toBe(0, $output);
        expect(file_exists($sandbox . '/main-command-started'))->toBeTrue('the main command never ran: ' . $output);
        // The user is told why, and what the app needs instead.
        expect($output)->toContain('Operation not permitted');
        expect($output)->toMatch('/warning.*' . preg_quote(CHOWN_DATA_FOLDER, '/') . '/i');
    } finally {
        chownRemoveSandbox($sandbox);
    }
});

test('the data folder and the app folders are still handed to www-data when chown works', function () {
    $sandbox = chownSandbox(dataFolderDeniesChown: false);

    try {
        [$exitCode, $output] = chownRunEntrypoint($sandbox);

        expect($exitCode)->toBe(0, $output);
        expect($output)->not->toMatch('/warning/i');

        $chowned = [];
        foreach (file($sandbox . '/chown.log', FILE_IGNORE_NEW_LINES) as $call) {
            expect($call)->toStartWith('-R www-data:www-data ');
            $chowned = array_merge($chowned, array_slice(explode(' ', $call), 2));
        }
        sort($chowned);
        expect($chowned)->toBe([CHOWN_DATA_FOLDER, 'bootstrap/cache', 'database', 'storage']);
    } finally {
        chownRemoveSandbox($sandbox);
    }
});
