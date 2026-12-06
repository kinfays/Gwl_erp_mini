<?php

namespace App\Services\Agent\Reports;

/**
 * How a customer is written in a report file for someone without the module's "customer details" permission
 * (docs/24-agent-platform.md, Reports): the initials of the name and the last 4 digits of the account. Used by the slots that
 * put customer rows in a file; the model never sees either form.
 */
class Mask
{
    public static function name(?string $name): string
    {
        $initials = [];

        foreach (preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (preg_match('/[\p{L}\p{N}]/u', $word, $letter)) {
                $initials[] = mb_strtoupper($letter[0]).'.';
            }
        }

        return $initials === [] ? '—' : implode(' ', array_slice($initials, 0, 4));
    }

    public static function account(?string $account): string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $account);

        return $digits === '' ? '—' : '••••'.substr($digits, -4);
    }
}
