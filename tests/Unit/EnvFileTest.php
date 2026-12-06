<?php

declare(strict_types=1);
use Illuminate\Support\Facades\File;

it('makes a variable from a .env file visible to requiresEnv', function (): void {
    $directory = sys_get_temp_dir().'/computer-env-'.bin2hex(random_bytes(4));
    mkdir($directory);
    file_put_contents($directory.'/.env', "COMPUTER_TEST_ENVFILE_PROBE=from-file\n");

    try {
        expect(getenv('COMPUTER_TEST_ENVFILE_PROBE'))->toBeFalse();

        loadEnvFile($directory);
        requiresEnv('COMPUTER_TEST_ENVFILE_PROBE');

        expect(getenv('COMPUTER_TEST_ENVFILE_PROBE'))->toBe('from-file');
    } finally {
        putenv('COMPUTER_TEST_ENVFILE_PROBE');
        File::delete($directory.'/.env');
        rmdir($directory);
    }
});
