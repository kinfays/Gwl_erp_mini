<?php

namespace Tests\Feature\Distribution;

use App\Livewire\Distribution\DistrictYear;
use App\Livewire\Distribution\MonthView;
use App\Models\DistSivReading;
use Livewire\Livewire;

class DistributionScreensTest extends DistributionTestCase
{
    public function test_the_month_view_lists_every_district_with_entry_where_it_is_due_and_the_region_total(): void
    {
        $officer = $this->officer();
        $this->recordAmasaman($officer, null, 3);

        Livewire::actingAs($officer)->test(MonthView::class, ['year' => 2026, 'month' => 10])
            ->assertSee('Amasaman District')
            ->assertSee('Sowutuom')
            ->assertSee('Odorkor')
            ->assertDontSee('Head Office')
            ->assertDontSee('Accra West Regional Office')
            ->assertSee('3,874,954.22')
            ->assertSee('Initial volume (m3) for Odorkor', false)
            ->assertSee('0 of 3 districts entered')
            ->assertSee('Not yet recorded')
            ->set('entries.'.$this->amasaman->id.'.final', '3,936,523.852')
            ->assertSee('61,569.63')
            ->call('save', $this->amasaman->id)
            ->assertHasNoErrors()
            ->assertSee('1 of 3 districts entered');

        $this->assertSame('61569.632', DistSivReading::query()->where('district_id', $this->amasaman->id)->whereDate('period_month', '2026-10-01')->sole()->volume_supplied);
    }

    public function test_a_district_that_cannot_take_the_month_says_why(): void
    {
        $officer = $this->officer();
        $this->recordAmasaman($officer, null, 1);

        Livewire::actingAs($officer)->test(MonthView::class, ['year' => 2026, 'month' => 10])
            ->assertSee('Enter August 2026 first.')
            ->call('save', $this->amasaman->id)
            ->assertHasErrors('entries.'.$this->amasaman->id.'.final_volume');
    }

    public function test_a_first_reading_from_the_month_view_takes_a_typed_initial(): void
    {
        Livewire::actingAs($this->officer())->test(MonthView::class, ['year' => 2026, 'month' => 7])
            ->set('entries.'.$this->odorkor->id.'.initial', '1,000')
            ->set('entries.'.$this->odorkor->id.'.final', '1,250.5')
            ->assertSee('250.50')
            ->call('save', $this->odorkor->id)
            ->assertHasNoErrors();

        $this->assertSame('250.500', DistSivReading::query()->where('district_id', $this->odorkor->id)->sole()->volume_supplied);
    }

    public function test_the_year_view_is_the_excel_sheet_with_edit_and_void_on_the_latest_month(): void
    {
        $officer = $this->officer();
        [, , , $october] = $this->recordAmasaman($officer);

        Livewire::actingAs($officer)->test(DistrictYear::class, ['districtId' => $this->amasaman->id])
            ->assertSet('year', 2026)
            ->assertSee('3,692,194.07')
            ->assertSee('61,569.63')
            ->assertSee('244,329.78')
            ->assertSee('Not yet recorded')
            ->assertSee('Final volume (m3) for November 2026', false)
            ->call('startEdit', $october->id)
            ->set('edit.final_volume', '3,936,600')
            ->assertSee('61,645.78')
            ->call('saveEdit')
            ->assertHasNoErrors()
            ->call('startVoid', $october->id)
            ->call('confirmVoid')
            ->assertHasErrors('void.reason')
            ->set('voidReason', 'Meter misread')
            ->call('confirmVoid')
            ->assertHasNoErrors()
            ->assertSee('Final volume (m3) for October 2026', false);

        $this->assertNotNull($october->fresh()->voided_at);
    }

    public function test_the_officer_can_switch_district_in_the_year_view(): void
    {
        Livewire::actingAs($this->officer())->test(DistrictYear::class, ['districtId' => $this->amasaman->id])
            ->set('switchTo', $this->sowutuom->id)
            ->assertRedirect(route('distribution.district', ['district' => $this->sowutuom->id, 'year' => 2026]));

        Livewire::actingAs($this->officer())->test(DistrictYear::class, ['districtId' => $this->amasaman->id])
            ->set('switchTo', $this->kumasi->id)
            ->assertNotFound();
    }

    public function test_a_district_manager_sees_one_row_and_no_controls(): void
    {
        $officer = $this->officer();
        $this->recordAmasaman($officer);
        $manager = $this->districtManager('DM001', $this->amasaman);

        Livewire::actingAs($manager)->test(MonthView::class, ['year' => 2026, 'month' => 10])
            ->assertSee('You are seeing your own district.')
            ->assertSee('Amasaman District')
            ->assertDontSee('Sowutuom')
            ->assertSee('1 of 1 districts entered')
            ->assertDontSeeHtml('wire:click="save(');

        Livewire::actingAs($manager)->test(DistrictYear::class, ['districtId' => $this->amasaman->id])
            ->assertSee('61,569.63')
            ->assertDontSeeHtml('wire:click="startEdit(')
            ->assertDontSeeHtml('wire:click="record"')
            ->assertDontSeeHtml('wire:model.live="switchTo"')
            ->call('startEdit', DistSivReading::query()->latest('period_month')->value('id'))
            ->assertForbidden();

        Livewire::actingAs($manager)->test(DistrictYear::class, ['districtId' => $this->sowutuom->id])->assertNotFound();
    }

    public function test_super_admin_picks_the_region_of_the_month_view(): void
    {
        Livewire::actingAs($this->superAdmin())->test(MonthView::class, ['year' => 2026, 'month' => 10])
            ->assertSet('regionId', $this->accraWest->id)
            ->assertSee('Amasaman District')
            ->assertDontSee('Kumasi')
            ->set('regionId', $this->ashanti->id)
            ->assertSee('Kumasi')
            ->assertDontSee('Amasaman District');
    }
}
