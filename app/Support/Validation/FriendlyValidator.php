<?php

namespace App\Support\Validation;

use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * The safety net for field names in validation messages. A name given by the code (messages' attributes,
 * validationAttributes(), attributes(), a #[Validate(as:)] label or a language file) always wins. Only a field nobody
 * named is worded here, so it never shows a "form." prefix, a row path or a trailing database "id".
 *
 * Registered for every validator in AppServiceProvider, so Livewire components, form requests, controllers and services
 * are all covered. It changes wording only: no rule, message key or error bag key.
 *
 * It is a fallback, not the way to name a field: give each field the name on its screen
 * (tests/Feature/Validation/ValidationNameGuardTest fails when one is missing).
 */
class FriendlyValidator extends Validator
{
    /** Fields whose "ID" is what the screen itself calls them. */
    private const REAL_IDS = ['staff_id' => 'staff ID'];

    public function getDisplayableAttribute($attribute)
    {
        $primary = $this->getPrimaryAttribute($attribute);

        foreach (array_unique([$attribute, $primary]) as $name) {
            $given = $this->getAttributeFromLocalArray($name) ?: $this->getAttributeFromTranslations($name);

            if ($given) {
                return $given;
            }
        }

        return $this->wordsFor((string) $attribute);
    }

    private function wordsFor(string $attribute): string
    {
        $path = explode('.', $attribute);
        $field = null;
        $row = null;
        $item = null;

        // The innermost real word names the field; a number after or before it says which row.
        for ($i = count($path) - 1; $i >= 0; $i--) {
            $segment = $path[$i];

            if (! ctype_digit($segment) && $segment !== '*') {
                $field = $segment;

                break;
            }

            $item ??= $this->position(array_slice($path, 0, $i), $segment);
        }

        for ($j = ($i ?? 0) - 1; $j >= 0 && $row === null; $j--) {
            $row = $this->position(array_slice($path, 0, $j), $path[$j]);
        }

        $name = $this->plain($field ?? '');

        if ($item !== null) {
            $name .= ' (item '.$item.')';
        }

        return $row === null ? $name : $name.' on line '.$row;
    }

    private function plain(string $field): string
    {
        if (isset(self::REAL_IDS[Str::snake($field)])) {
            return self::REAL_IDS[Str::snake($field)];
        }

        $words = trim(str_replace(['_', '-'], ' ', Str::snake(str_replace('ID', 'Id', $field))));
        $words = trim((string) preg_replace('/(^| )ids?$/', '', $words));

        return $words === '' ? 'selection' : $words;
    }

    /**
     * The line number of a numeric key, counted from 1, or null when the key is not a position: some forms key their
     * rows by a record's id, which must not be read out as a line.
     */
    private function position(array $parent, string $key): ?int
    {
        if (! ctype_digit($key)) {
            return null;
        }

        $rows = $parent === [] ? $this->data : data_get($this->data, implode('.', $parent));

        return is_array($rows) && array_is_list($rows) && isset($rows[(int) $key]) ? (int) $key + 1 : null;
    }
}
