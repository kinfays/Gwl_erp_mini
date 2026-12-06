<?php

namespace App\Services\Agent;

use App\Services\Agent\Contracts\AgentModule;
use App\Services\Agent\Contracts\AgentTool;
use Illuminate\Support\Facades\Log;

/**
 * Every tool result passes through here on its way to the model (docs/24-agent-platform.md, "Personal data"). This is the
 * structural protection that no customer's personal data reaches the model; the system prompt is not relied on for it.
 *
 * A result is accepted only when:
 *  - every field is on the tool's own allowlist (AgentTool::allowedFields(); `*` = any key, `true` = a scalar leaf);
 *  - no field name is on the platform deny-list or the module's sensitiveFields();
 *  - no text value looks like personal data: an e-mail address, a Ghana phone number, or a long unbroken run of digits
 *    (account and meter numbers; figures reach the model formatted, with thousands separators, so they never match).
 * Anything else is dropped whole (never trimmed and passed on) and a warning with COUNTS only is logged.
 */
class AgentPayloadGuard
{
    /** Field names that never reach the model, whatever a tool's allowlist says (compared case-insensitively). */
    public const DENY_KEYS = [
        'account', 'account_no', 'account_number', 'account_name', 'customer', 'customer_name', 'meter', 'meter_no',
        'meter_number', 'phone', 'phone_number', 'telephone', 'mobile', 'msisdn', 'email', 'e_mail', 'email_address',
        'address', 'postal_address', 'gps', 'staff_id', 'full_name', 'password', 'token', 'api_key',
    ];

    /** @var list<string> */
    public const VALUE_PATTERNS = [
        'email' => '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
        'phone' => '/(?<!\d)(?:\+?233|0)\s?[235]\d(?:[\s\-]?\d){7}(?!\d)/',
        'long_number' => '/\d{6,}/',
    ];

    /**
     * @return array{ok: bool, result: array|null, problems: int}
     */
    public function check(AgentModule $module, AgentTool $tool, array $result): array
    {
        $deny = array_map('strtolower', array_merge(self::DENY_KEYS, $module->sensitiveFields()));
        $problems = $this->walk($result, $tool->allowedFields(), $deny);

        if ($problems > 0) {
            // Counts only: never the field, the value or the arguments.
            Log::warning('agent.payload_withheld', ['module' => $module->slug(), 'tool' => $tool->name(), 'problems' => $problems]);

            return ['ok' => false, 'result' => null, 'problems' => $problems];
        }

        return ['ok' => true, 'result' => $result, 'problems' => 0];
    }

    /** Whether a single text value looks like personal data (also used by tests and the report renderer's checks). */
    public static function looksPersonal(string $value): bool
    {
        foreach (self::VALUE_PATTERNS as $pattern) {
            if (preg_match($pattern, $value)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $deny */
    protected function walk(mixed $value, mixed $shape, array $deny): int
    {
        if ($shape === true) {
            if (is_array($value) || is_object($value)) {
                return 1;
            }

            return is_string($value) && self::looksPersonal($value) ? 1 : 0;
        }

        if (! is_array($shape)) {
            return 1;
        }

        if ($value === null) {
            return 0;
        }

        if (! is_array($value)) {
            return 1;
        }

        $problems = 0;

        foreach ($value as $key => $item) {
            if (is_string($key) && in_array(strtolower($key), $deny, true)) {
                $problems++;

                continue;
            }

            $next = array_key_exists((string) $key, $shape) ? $shape[(string) $key] : ($shape['*'] ?? null);

            if ($next === null) {
                $problems++;

                continue;
            }

            $problems += $this->walk($item, $next, $deny);
        }

        return $problems;
    }
}
