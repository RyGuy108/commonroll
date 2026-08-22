#!/usr/bin/env php
<?php

declare(strict_types=1);

use ChurchCRM\Plugins\IskconCommunications\AudienceBuilder;

require dirname(__DIR__, 2) . '/integrations/churchcrm-plugins/iskcon-communications/src/AudienceBuilder.php';

function communicationAudienceAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$people = [
    [
        'id' => 1,
        'firstName' => 'Anaya',
        'lastName' => 'Test',
        'email' => ' ANAYA@EXAMPLE.INVALID ',
        'mobilePhone' => '(512) 555-0101',
        'familyActive' => true,
        'doNotEmail' => false,
        'source' => 'Website',
        'emailConsent' => 'Confirmed',
        'whatsAppConsent' => 'Declined',
        'interests' => 'events, newsletter',
    ],
    [
        'id' => 2,
        'firstName' => 'Bhavya',
        'lastName' => 'Shared',
        'email' => 'shared@example.invalid',
        'mobilePhone' => '+1 512 555 0202',
        'familyActive' => true,
        'doNotEmail' => false,
        'source' => 'Google Sheets',
        'emailConsent' => 'Confirmed',
        'whatsAppConsent' => 'Confirmed',
        'interests' => 'volunteering',
    ],
    [
        'id' => 3,
        'firstName' => 'Chandra',
        'lastName' => 'Shared',
        'email' => 'SHARED@example.invalid',
        'mobilePhone' => '5125550202',
        'familyActive' => true,
        'doNotEmail' => false,
        'source' => 'Email List',
        'emailConsent' => 'Declined',
        'whatsAppConsent' => '',
        'interests' => 'events',
    ],
    [
        'id' => 4,
        'firstName' => 'Dev',
        'lastName' => 'Duplicate',
        'email' => 'duplicate@example.invalid',
        'mobilePhone' => '+15125550303',
        'familyActive' => true,
        'doNotEmail' => false,
        'source' => 'Website',
        'emailConsent' => 'Confirmed',
        'whatsAppConsent' => 'Confirmed',
        'interests' => 'newsletter',
    ],
    [
        'id' => 5,
        'firstName' => 'Esha',
        'lastName' => 'Duplicate',
        'email' => 'duplicate@example.invalid',
        'mobilePhone' => '5125550303',
        'familyActive' => true,
        'doNotEmail' => false,
        'source' => 'WhatsApp',
        'emailConsent' => 'confirmed',
        'whatsAppConsent' => 'confirmed',
        'interests' => ['newsletter'],
    ],
    [
        'id' => 6,
        'firstName' => 'Farah',
        'lastName' => 'Suppressed',
        'email' => 'suppressed@example.invalid',
        'mobilePhone' => '',
        'familyActive' => true,
        'doNotEmail' => true,
        'source' => 'Email List',
        'emailConsent' => 'Confirmed',
        'whatsAppConsent' => 'Declined',
        'interests' => 'events',
    ],
    [
        'id' => 7,
        'firstName' => 'Gita',
        'lastName' => 'Inactive',
        'email' => 'inactive@example.invalid',
        'mobilePhone' => '+15125550404',
        'familyActive' => false,
        'doNotEmail' => false,
        'source' => 'Website',
        'emailConsent' => 'Confirmed',
        'whatsAppConsent' => 'Confirmed',
        'interests' => 'events',
    ],
    [
        'id' => 8,
        'firstName' => 'Hari',
        'lastName' => 'Invalid',
        'email' => 'not-an-email',
        'mobilePhone' => '12',
        'familyActive' => true,
        'doNotEmail' => false,
        'source' => 'Website',
        'emailConsent' => 'Confirmed',
        'whatsAppConsent' => 'Confirmed',
        'interests' => 'events',
    ],
    [
        'id' => 9,
        'firstName' => 'Ila',
        'lastName' => 'Classes',
        'email' => 'classes@example.invalid',
        'mobilePhone' => '',
        'familyActive' => true,
        'doNotEmail' => false,
        'source' => 'Website',
        'emailConsent' => 'Confirmed',
        'whatsAppConsent' => 'Declined',
        'interests' => 'classes',
    ],
    [
        'id' => 10,
        'firstName' => 'Jaya',
        'lastName' => 'WhatsApp',
        'email' => '',
        'mobilePhone' => '+91 98765 43210',
        'familyActive' => true,
        'doNotEmail' => false,
        'source' => 'WhatsApp',
        'emailConsent' => 'Declined',
        'whatsAppConsent' => 'Confirmed',
        'interests' => 'events',
    ],
];

$builder = new AudienceBuilder();
$email = $builder->build($people, 'email');
communicationAudienceAssert($email['summary']['eligibleRecipients'] === 3, 'The all-email audience count is wrong.');
communicationAudienceAssert($email['summary']['representedPeople'] === 4, 'Eligible email people were not counted.');
communicationAudienceAssert($email['summary']['consentBlockedRecipients'] === 1, 'Shared conflicting email consent was not blocked.');
communicationAudienceAssert($email['summary']['doNotEmailRecipients'] === 1, 'Do Not Email was not enforced.');
communicationAudienceAssert($email['summary']['inactiveFamilyPeople'] === 1, 'The inactive-family person was not excluded.');
communicationAudienceAssert($email['summary']['missingContactPeople'] === 2, 'Missing or invalid emails were not counted.');
communicationAudienceAssert($email['summary']['duplicatesMerged'] === 1, 'Confirmed duplicate emails were not merged.');
communicationAudienceAssert(
    array_column($email['recipients'], 'contact') === [
        'anaya@example.invalid',
        'classes@example.invalid',
        'duplicate@example.invalid',
    ],
    'Email normalization or deterministic sorting changed.'
);

$events = $builder->build($people, 'email', 'events');
communicationAudienceAssert($events['summary']['eligibleRecipients'] === 1, 'The email interest filter is too broad.');
communicationAudienceAssert($events['recipients'][0]['personIds'] === [1], 'The wrong person passed the events filter.');
communicationAudienceAssert($events['summary']['interestFilteredRecipients'] === 2, 'Filtered email contact points were not counted.');

$suppressionBuilder = new AudienceBuilder(
    static fn (string $channel, string $contact): bool => $channel === 'email'
        && $contact === 'anaya@example.invalid'
);
$suppressedEmail = $suppressionBuilder->build($people, 'email');
communicationAudienceAssert($suppressedEmail['summary']['suppressedRecipients'] === 1, 'A delivery suppression was not counted.');
communicationAudienceAssert(
    !in_array('anaya@example.invalid', array_column($suppressedEmail['recipients'], 'contact'), true),
    'A delivery-suppressed contact remained in the audience.'
);

$whatsApp = $builder->build($people, 'whatsapp');
communicationAudienceAssert($whatsApp['summary']['eligibleRecipients'] === 2, 'The WhatsApp audience count is wrong.');
communicationAudienceAssert($whatsApp['summary']['consentBlockedRecipients'] === 2, 'WhatsApp consent conflicts were not blocked.');
communicationAudienceAssert($whatsApp['summary']['duplicatesMerged'] === 1, 'Confirmed duplicate phones were not merged.');
communicationAudienceAssert(
    array_column($whatsApp['recipients'], 'contact') === ['+15125550303', '+919876543210'],
    'Phone normalization or WhatsApp sorting changed.'
);

foreach ([['sms', 'all'], ['email', 'unsupported']] as [$channel, $interest]) {
    try {
        $builder->build($people, $channel, $interest);
        throw new RuntimeException('An unsupported audience selection was accepted.');
    } catch (InvalidArgumentException) {
    }
}

echo "ISKCON communication audience tests passed.\n";
