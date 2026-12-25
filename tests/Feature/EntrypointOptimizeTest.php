<?php

use Illuminate\Support\Facades\Process;

/*
 | The container entrypoint caches configuration, routes and events when it starts in production, after the
 | deployment's environment variables are known (never at build time). `php` is replaced by a stub that records
 | its arguments, so nothing is really cached here.
 */

function entrypointCalls(string $environment): array
{
    $dir = sys_get_temp_dir().'/entrypoint-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/php', "#!/bin/sh\necho \"$@\" >> {$dir}/calls\n");
    chmod($dir.'/php', 0755);

    Process::path(base_path())
        ->env(['PATH' => $dir.':'.getenv('PATH'), 'APP_ENV' => $environment, 'APP_KEY' => 'base64:test', 'RUN_MIGRATIONS' => 'false'])
        ->run(['sh', 'docker/entrypoint.sh', 'true'])
        ->throw();

    $calls = file_exists($dir.'/calls') ? file($dir.'/calls', FILE_IGNORE_NEW_LINES) : [];
    array_map('unlink', glob($dir.'/*'));
    rmdir($dir);

    return $calls;
}

it('caches configuration, routes and events when it starts in production', function () {
    expect(entrypointCalls('production'))->toContain('artisan optimize --no-interaction');
});

it('does not cache anything when it starts in local', function () {
    expect(entrypointCalls('local'))->not->toContain('artisan optimize --no-interaction');
});
