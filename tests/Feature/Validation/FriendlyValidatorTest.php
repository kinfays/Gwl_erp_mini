<?php

namespace Tests\Feature\Validation;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Livewire\Component;
use Livewire\Livewire;
use Tests\TestCase;

/** The central safety net: what a field nobody named is called, and that a name given by the code still wins. */
class FriendlyValidatorTest extends TestCase
{
    public function test_a_field_nobody_named_loses_its_prefix_and_its_trailing_id(): void
    {
        $this->assertSame('The district field is required.', $this->firstError(['form.district_id' => 'required']));
        $this->assertSame('The assigned to employee field is required.', $this->firstError(['form.assigned_to_employee_id' => 'required']));
        $this->assertSame('The department field is required.', $this->firstError(['departmentId' => 'required']));
        $this->assertSame('The staff ID field is required.', $this->firstError(['person.staff_id' => 'required']));
        $this->assertSame('The selection field is required.', $this->firstError(['form.id' => 'required']));
    }

    public function test_a_repeating_row_reads_as_a_line_number(): void
    {
        $this->assertSame(
            'The quantity on line 2 field is required.',
            $this->firstError(['lines.*.quantity' => 'required'], ['lines' => [['quantity' => 1], ['quantity' => '']]]),
        );
        $this->assertSame(
            'The roles (item 2) field must be an integer.',
            $this->firstError(['roles.*' => 'integer'], ['roles' => [1, 'x']]),
        );
    }

    public function test_a_record_id_used_as_a_row_key_is_not_read_out_as_a_line(): void
    {
        $this->assertSame(
            'The notes field must be a string.',
            $this->firstError(['notes.4182' => 'string'], ['notes' => [4182 => ['x']]]),
        );
    }

    public function test_a_name_given_by_the_code_still_wins(): void
    {
        $this->assertSame(
            'The location field is required.',
            $this->firstError(['form.district_id' => 'required'], attributes: ['form.district_id' => 'location']),
        );
        $this->assertSame(
            'The quantity on line 1 field is required.',
            $this->firstError(['lines.*.qty' => 'required'], ['lines' => [['qty' => '']]], ['lines.*.qty' => 'quantity on line :position']),
        );
    }

    public function test_the_other_field_in_a_sentence_is_named_too(): void
    {
        $this->assertSame(
            'The to date field must be a date after from date.',
            $this->firstError(
                ['form.to_date' => 'after:form.from_date'],
                ['form' => ['from_date' => '2026-05-02', 'to_date' => '2026-05-01']],
            ),
        );
    }

    public function test_the_unclear_default_sentences_say_what_to_do(): void
    {
        $this->assertSame('Choose a valid severity from the list.', $this->firstError(['form.severity' => 'in:low,high'], ['form' => ['severity' => 'x']]));
    }

    public function test_it_applies_to_an_ordinary_request(): void
    {
        Route::post('/_validation-probe', fn (Request $request) => $request->validate(['form.district_id' => 'required']));

        $this->postJson('/_validation-probe', [])
            ->assertStatus(422)
            ->assertJsonPath('errors', ['form.district_id' => ['The district field is required.']]);
    }

    public function test_it_applies_to_a_livewire_component(): void
    {
        $component = Livewire::test(UnnamedFieldsForm::class)->call('save');

        $this->assertSame('The ict asset model field is required.', $component->errors()->first('form.ict_asset_model_id'));
    }

    public function test_the_sign_in_form_says_staff_id(): void
    {
        $this->post('https://localhost/login', [])
            ->assertSessionHasErrors(['staff_id' => 'The staff ID field is required.']);
    }

    private function firstError(array $rules, array $data = [], array $attributes = []): string
    {
        return Validator::make($data, $rules, [], $attributes)->errors()->first();
    }
}

class UnnamedFieldsForm extends Component
{
    public array $form = ['ict_asset_model_id' => null];

    public function save(): void
    {
        $this->validate(['form.ict_asset_model_id' => 'required']);
    }

    public function render(): string
    {
        return '<div></div>';
    }
}
