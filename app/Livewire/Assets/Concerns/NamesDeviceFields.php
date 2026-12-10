<?php

namespace App\Livewire\Assets\Concerns;

/**
 * The names and sentences the device forms (Assets, Phone devices, Network devices) use in validation messages. One
 * list, so the three cannot drift apart. A screen overrides a name only where its own label differs.
 */
trait NamesDeviceFields
{
    /** @return array<string, string> */
    protected function deviceFieldNames(): array
    {
        return [
            'form.asset_name' => 'asset name',
            'form.asset_type' => 'type',
            'form.serial_number' => 'serial number',
            'form.ict_asset_model_id' => 'model',
            'form.status' => 'status',
            'form.status_reason' => 'status reason',
            'form.is_general_use' => 'general use',
            'form.assigned_to_employee_id' => 'assigned to',
            'form.district_id' => 'location',
            'form.actual_location' => 'actual location',
            'form.purchased_at' => 'date',
            'assignmentChange' => 'kind of change',
        ];
    }

    /** @return array<string, string> */
    protected function deviceFieldMessages(): array
    {
        return [
            'form.status_reason.required' => 'Give a reason when the status is Damaged.',
            'form.asset_type.in' => 'Choose a type from the list.',
            'form.ict_asset_model_id.integer' => 'Choose a model from the list.',
            'form.ict_asset_model_id.exists' => 'Choose a model from the list.',
            'form.assigned_to_employee_id.integer' => 'Choose a person from the list.',
            'form.assigned_to_employee_id.exists' => 'Choose a person from the list.',
            'form.district_id.integer' => 'Choose a location from the list.',
        ];
    }
}
