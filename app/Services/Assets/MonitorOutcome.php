<?php

namespace App\Services\Assets;

/**
 * What one save did to monitors that the person should be told: which ones the rules released (disconnected and
 * unassigned), and anything that could not be carried over. A disconnect the person asked for is not in $released.
 */
final class MonitorOutcome
{
    /** @var list<string> asset names */
    public array $released = [];

    /** @var list<string> whole sentences */
    public array $warnings = [];

    /** One message for a warning toast, or null when there is nothing to say. */
    public function message(): ?string
    {
        $parts = $this->warnings;

        if ($this->released !== []) {
            array_unshift($parts, (count($this->released) === 1 ? 'Monitor disconnected and unassigned: ' : 'Monitors disconnected and unassigned: ')
                .implode(', ', $this->released).'.');
        }

        return $parts === [] ? null : implode(' ', $parts);
    }
}
