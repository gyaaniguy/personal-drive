<?php

/*
 * Apache does not hand the Authorization header to PHP on its own, so a
 * "Bearer <token>" API request arrives without it and Sanctum answers 401.
 * public/.htaccess must copy the header into HTTP_AUTHORIZATION, and it must
 * do so before the front controller rule ends rewriting with [L].
 */

function htaccessRewriteLines(): array
{
    $lines = array_map('trim', file(dirname(__DIR__, 2) . '/public/.htaccess'));

    return array_values(array_filter(
        $lines,
        fn (string $line) => $line !== '' && !str_starts_with($line, '#')
    ));
}

function htaccessLineIndex(array $lines, string $pattern): ?int
{
    foreach ($lines as $index => $line) {
        if (preg_match($pattern, $line) === 1) {
            return $index;
        }
    }

    return null;
}

test('htaccess passes the Authorization header to PHP for API bearer tokens', function () {
    $lines = htaccessRewriteLines();

    $passRule = htaccessLineIndex(
        $lines,
        '/^RewriteRule\s+\S+\s+-\s+\[E=HTTP_AUTHORIZATION:%\{HTTP:Authorization\}\]$/i'
    );

    expect($passRule)->not->toBeNull('public/.htaccess never sets HTTP_AUTHORIZATION');
    expect($lines[$passRule - 1] ?? '')->toMatch('/^RewriteCond\s+%\{HTTP:Authorization\}\s+\.$/i');
});

test('htaccess sets the Authorization header before routing to index.php', function () {
    $lines = htaccessRewriteLines();

    $passRule = htaccessLineIndex($lines, '/^RewriteRule\s.*E=HTTP_AUTHORIZATION:/i');
    $frontController = htaccessLineIndex($lines, '/^RewriteRule\s+\^\s+index\.php\s+\[L\]$/i');
    $engineOn = htaccessLineIndex($lines, '/^RewriteEngine\s+On$/i');

    expect($passRule)->not->toBeNull('public/.htaccess never sets HTTP_AUTHORIZATION');
    expect($frontController)->not->toBeNull();
    expect($passRule)->toBeGreaterThan($engineOn)->toBeLessThan($frontController);
});
