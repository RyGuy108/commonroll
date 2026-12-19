<?php

declare(strict_types=1);

use ChurchCRM\Utils\PhoneUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$us = '(999) 999-9999';

Assert::same('(512) 555-0103', PhoneUtils::format('5125550103', $us), 'bare digits get the format');
Assert::same('(512) 555-0103', PhoneUtils::format('512-555-0103', $us), 'dashes become the format');
Assert::same('(512) 555-0103', PhoneUtils::format('+1 512 555 0103', $us), 'a leading country code 1 is dropped');
Assert::same('(512) 555-0103', PhoneUtils::format('(512) 555-0103', $us), 'an already formatted number is unchanged');
Assert::same('555-0103', PhoneUtils::format('555-0103', $us), 'a short number stays as stored');
Assert::same('512-555-0103 x12', PhoneUtils::format('512-555-0103 x12', $us), 'an extension stays as stored');
Assert::same('+44 20 7946 0958', PhoneUtils::format('+44 20 7946 0958', $us), 'an international number stays as stored');
Assert::same('', PhoneUtils::format('  ', $us), 'blank stays blank');
