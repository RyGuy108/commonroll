<?php

declare(strict_types=1);

namespace Iskcon\Shared;

use RuntimeException;

function readSecret(string $name): string
{
    $directValue = trim((string) getenv($name));
    $file = trim((string) getenv($name . '_FILE'));
    if ($directValue !== '' && $file !== '') {
        throw new RuntimeException("Configure either {$name} or {$name}_FILE, not both.");
    }
    if ($file === '') {
        return $directValue;
    }
    if (!is_file($file) || !is_readable($file)) {
        throw new RuntimeException("The secret file for {$name} is unavailable.");
    }
    $size = filesize($file);
    if (!is_int($size) || $size < 1 || $size > 8192) {
        throw new RuntimeException("The secret file for {$name} has an invalid size.");
    }
    $value = file_get_contents($file);
    if (!is_string($value) || str_contains($value, "\0")) {
        throw new RuntimeException("The secret file for {$name} could not be read safely.");
    }
    $value = trim($value);
    if ($value === '') {
        throw new RuntimeException("The secret file for {$name} is empty.");
    }

    return $value;
}
