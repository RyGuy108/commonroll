<?php

namespace ChurchCRM\Utils;

use ChurchCRM\dto\SystemConfig;

/**
 * Shows stored phone numbers in the site's phone format, however they were typed.
 * A number saved as bare digits (as admins often enter it) reads the same as one
 * typed through the masked field.
 */
class PhoneUtils
{
    /** Format a stored number with the configured sPhoneFormat for display. */
    public static function display(?string $phone): string
    {
        return self::format((string) $phone, (string) SystemConfig::getValue('sPhoneFormat'));
    }

    /**
     * Put the digits of $phone into $pattern, where each 9 stands for one digit.
     * Leaves the number as stored when the digit count does not fit the pattern,
     * such as an extension or an international number.
     */
    public static function format(string $phone, string $pattern): string
    {
        $phone = trim($phone);
        $slots = substr_count($pattern, '9');
        if ($phone === '' || $slots === 0 || preg_match('/[^0-9()+.\-\s]/', $phone)) {
            return $phone;
        }

        $digits = preg_replace('/\D/', '', $phone);
        // A leading 1 is the North American country code: drop it when the rest fits.
        if (strlen($digits) === $slots + 1 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) !== $slots) {
            return $phone;
        }

        $out = '';
        $next = 0;
        foreach (str_split($pattern) as $char) {
            $out .= $char === '9' ? $digits[$next++] : $char;
        }

        return $out;
    }
}
