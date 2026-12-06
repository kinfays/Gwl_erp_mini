<?php

namespace App\Services\Agent\Reports;

use App\Services\Agent\AgentPayloadGuard;

/**
 * Cleans every piece of text the MODEL wrote before it goes into a report (title, headings, paragraphs): plain text only (tags
 * and control characters removed, line breaks kept), a length cap, and anything shaped like an e-mail address, a phone number
 * or an account/meter number (AgentPayloadGuard::VALUE_PATTERNS) replaced by "[removed]". The renderers escape it again for
 * their own format; this is the content rule, not the escaping.
 */
class SafeText
{
    public const REMOVED = '[removed]';

    public static function clean(mixed $text, int $max): string
    {
        $text = is_scalar($text) ? (string) $text : '';
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = strip_tags($text);
        $text = (string) preg_replace('/[^\P{C}\n]/u', '', $text);

        foreach (AgentPayloadGuard::VALUE_PATTERNS as $pattern) {
            $text = (string) preg_replace($pattern, self::REMOVED, $text);
        }

        $text = (string) preg_replace("/[ \t]+/", ' ', $text);
        $text = (string) preg_replace("/ ?\n ?/", "\n", $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

        return trim(mb_substr(trim($text), 0, $max));
    }

    /** One line (a title or heading): line breaks become spaces. */
    public static function line(mixed $text, int $max): string
    {
        return self::clean(str_replace(["\r\n", "\r", "\n"], ' ', is_scalar($text) ? (string) $text : ''), $max);
    }
}
