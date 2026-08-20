#!/usr/bin/env php
<?php

declare(strict_types=1);

use function Iskcon\Shared\readSecret;

require dirname(__DIR__, 2) . '/integrations/shared/Secrets.php';

function secretReaderAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$name = 'ISKCON_TEST_SECRET';
$path = sys_get_temp_dir() . '/iskcon-secret-reader-' . bin2hex(random_bytes(5));
try {
    putenv("{$name}=direct-fixture-value");
    putenv("{$name}_FILE");
    secretReaderAssert(readSecret($name) === 'direct-fixture-value', 'Direct development secrets stopped working.');

    file_put_contents($path, "file-fixture-value\n");
    chmod($path, 0600);
    putenv($name);
    putenv("{$name}_FILE={$path}");
    secretReaderAssert(readSecret($name) === 'file-fixture-value', 'A mounted production secret was not read.');

    putenv("{$name}=ambiguous-value");
    try {
        readSecret($name);
        throw new RuntimeException('Ambiguous direct and file secrets were accepted.');
    } catch (RuntimeException $error) {
        secretReaderAssert(
            str_contains($error->getMessage(), 'not both'),
            'The wrong error was returned for ambiguous secret sources.'
        );
    }

    echo "ISKCON secret reader tests passed.\n";
} finally {
    putenv($name);
    putenv("{$name}_FILE");
    if (is_file($path)) {
        unlink($path);
    }
}
