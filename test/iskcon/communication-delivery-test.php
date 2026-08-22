#!/usr/bin/env php
<?php

declare(strict_types=1);

use ChurchCRM\Plugins\IskconCommunications\SandboxDeliveryLedger;
use ChurchCRM\Plugins\IskconCommunications\SuppressionRegistry;

require dirname(__DIR__, 2) . '/integrations/churchcrm-plugins/iskcon-communications/src/AudienceBuilder.php';
require dirname(__DIR__, 2) . '/integrations/churchcrm-plugins/iskcon-communications/src/SuppressionRegistry.php';
require dirname(__DIR__, 2) . '/integrations/churchcrm-plugins/iskcon-communications/src/SandboxDeliveryLedger.php';

function deliveryAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$directory = sys_get_temp_dir() . '/iskcon-delivery-test-' . bin2hex(random_bytes(5));
$key = 'fictional-delivery-test-key-with-more-than-thirty-two-characters';
$suppressionPath = $directory . '/suppressions.jsonl';
$deliveryPath = $directory . '/delivery-events.jsonl';

try {
    $registry = new SuppressionRegistry($suppressionPath, $key);
    $first = $registry->suppress(
        'email',
        ' DEVOTEE@EXAMPLE.INVALID ',
        'Fictional contact requested opt-out',
        'unit-test',
        new DateTimeImmutable('2026-08-21T12:00:00+00:00')
    );
    deliveryAssert($first['created'], 'A new suppression was not recorded.');
    deliveryAssert($registry->isSuppressed('email', 'devotee@example.invalid'), 'Normalized suppression lookup failed.');
    $duplicate = $registry->suppress('email', 'devotee@example.invalid', 'Duplicate test', 'unit-test');
    deliveryAssert(!$duplicate['created'], 'A duplicate suppression event was created.');
    $summary = $registry->summary();
    deliveryAssert($summary['total'] === 1 && $summary['email'] === 1, 'Suppression summary is incorrect.');
    $suppressionLog = (string) file_get_contents($suppressionPath);
    deliveryAssert(!str_contains($suppressionLog, 'devotee@example.invalid'), 'Raw contact data entered the suppression log.');

    $ledger = new SandboxDeliveryLedger($deliveryPath, $key, 'sandbox');
    $check = $ledger->runSelfCheck('email', 'daily-self-check:2026-08-21:email');
    deliveryAssert(!$check['duplicate'] && $check['status'] === 'sandbox.accepted', 'Sandbox lifecycle did not complete.');
    $replay = $ledger->runSelfCheck('email', 'daily-self-check:2026-08-21:email');
    deliveryAssert($replay['duplicate'], 'Sandbox idempotency did not block a duplicate.');
    deliveryAssert($ledger->summary()['checks'] === 1, 'Sandbox summary counted a duplicate check.');
    deliveryAssert(!str_contains((string) file_get_contents($deliveryPath), '@'), 'Recipient-like data entered the delivery ledger.');

    $disabled = new SandboxDeliveryLedger($directory . '/disabled.jsonl', $key, 'disabled');
    try {
        $disabled->runSelfCheck('email', 'daily-self-check:2026-08-21:disabled');
        throw new RuntimeException('A sandbox check ran while delivery mode was disabled.');
    } catch (RuntimeException $error) {
        deliveryAssert(
            str_contains($error->getMessage(), 'disabled'),
            'The disabled delivery check failed for an unexpected reason.'
        );
    }

    echo "ISKCON communication delivery tests passed.\n";
} finally {
    foreach ([$suppressionPath, $deliveryPath, $directory . '/disabled.jsonl'] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    if (is_dir($directory)) {
        rmdir($directory);
    }
}
