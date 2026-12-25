<?php

use Illuminate\Support\Facades\Process;

/*
 | The published image has no .env and no APP_KEY of its own. docker-compose.hub.yml writes a key once into a named
 | volume and points APP_KEY_FILE at it. The entrypoint is run against an empty directory (APP_DIR) so the project's
 | own .env cannot supply a key, and `php` is a stub. The command it execs prints the APP_KEY it received.
 */

function entrypointKey(array $env, ?string $keyFileContent = null): array
{
    $dir = sys_get_temp_dir().'/entrypoint-key-'.bin2hex(random_bytes(4));
    mkdir($dir.'/app/vendor', 0777, true);
    mkdir($dir.'/bin');
    file_put_contents($dir.'/bin/php', "#!/bin/sh\nexit 0\n");
    chmod($dir.'/bin/php', 0755);

    if ($keyFileContent !== null) {
        file_put_contents($dir.'/app_key', $keyFileContent);
    }

    $result = Process::path(base_path())
        ->env($env + [
            'PATH' => $dir.'/bin:'.getenv('PATH'),
            'APP_DIR' => $dir.'/app',
            'APP_KEY' => '',
            'APP_KEY_FILE' => $dir.'/app_key',
            'RUN_MIGRATIONS' => 'false',
        ])
        ->run(['sh', 'docker/entrypoint.sh', 'sh', '-c', 'printf %s "$APP_KEY"']);

    array_map('unlink', array_merge(glob($dir.'/bin/*'), glob($dir.'/app_key')));
    rmdir($dir.'/bin');
    rmdir($dir.'/app/vendor');
    rmdir($dir.'/app');
    rmdir($dir);

    return [$result->successful(), $result->output(), $result->errorOutput()];
}

it('reads the key from APP_KEY_FILE when APP_KEY is empty', function () {
    [$ok, $key] = entrypointKey(['APP_ENV' => 'production'], "base64:from-the-file\n");

    expect($ok)->toBeTrue()
        ->and($key)->toBe('base64:from-the-file');
});

it('prefers an explicit APP_KEY over the file', function () {
    [$ok, $key] = entrypointKey(['APP_ENV' => 'production', 'APP_KEY' => 'base64:explicit'], "base64:from-the-file\n");

    expect($ok)->toBeTrue()
        ->and($key)->toBe('base64:explicit');
});

it('fails in production when there is no key and the file is missing', function () {
    [$ok, , $error] = entrypointKey(['APP_ENV' => 'production']);

    expect($ok)->toBeFalse()
        ->and($error)->toContain('APP_KEY is required');
});

it('fails in production when the key file is empty', function () {
    [$ok] = entrypointKey(['APP_ENV' => 'production'], '');

    expect($ok)->toBeFalse();
});

it('never prints the key it read', function () {
    [, , $error] = entrypointKey(['APP_ENV' => 'production'], "base64:secret-value\n");

    expect($error)->not->toContain('secret-value');
});
