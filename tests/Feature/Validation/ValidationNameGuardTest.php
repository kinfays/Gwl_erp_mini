<?php

namespace Tests\Feature\Validation;

use Tests\Support\Validation\ValidationInventory;
use Tests\TestCase;

/**
 * Catches a new form whose fields have no name. It reads every validation call in app/ and asks what each field would be
 * called from the names the code gives, WITHOUT the FriendlyValidator safety net, so the net cannot hide a missing name.
 *
 * A failure here means: add the field to validationAttributes() (Livewire), attributes() (form request) or the third
 * argument of the validate() call, using the label on the screen.
 */
class ValidationNameGuardTest extends TestCase
{
    public function test_no_validated_field_is_shown_with_a_prefix_an_underscore_or_an_id(): void
    {
        $inventory = new ValidationInventory(base_path());
        $fields = $inventory->fields();
        $problems = $inventory->problems();

        // If the reader stops finding forms, this test would pass while checking nothing.
        $this->assertGreaterThan(450, count($fields), 'The guard is no longer finding the validated fields.');

        foreach (['AssetsList', 'PhonesList', 'NetworkList', 'LoginRequest', 'DataImportService'] as $class) {
            $this->assertNotEmpty(
                array_filter($fields, fn (array $field) => class_basename($field['class']) === $class),
                "The guard no longer reads {$class}.",
            );
        }

        $this->assertSame(
            [],
            array_values(array_unique($inventory->unresolved)),
            'The guard cannot read the rules at these places, so their field names are not checked.',
        );

        $this->assertSame([], $problems, "These fields have no readable name:\n".implode("\n", $problems));
    }
}
