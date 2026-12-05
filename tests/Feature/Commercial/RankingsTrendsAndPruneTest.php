<?php

namespace Tests\Feature\Commercial;

use App\Livewire\Commercial\Rankings;
use App\Livewire\Commercial\Trends;
use App\Models\ComCustomerMonth;
use App\Models\ComRouteFact;
use App\Models\ComUpload;
use App\Services\Commercial\RankingService;
use App\Services\Commercial\TargetService;
use App\Services\Commercial\TrendService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Commercial\BillingWorkbook;

class RankingsTrendsAndPruneTest extends CommercialTestCase
{
    public function test_ranking_peers_return_only_the_allowed_columns_ties_share_a_rank(): void
    {
        $rcom = $this->rcom();
        $this->publishMonth($this->sampleMonth());

        // Monthly billing: Amasaman 216, Sowutuom 208, Odorkor 108. Targets make Amasaman and Odorkor 100 %, Sowutuom 50 %.
        app(TargetService::class)->save($rcom, $this->accraWest->id, 2026, [
            $this->amasaman->id => ['private' => ['billing' => '216']],
            $this->sowutuom->id => ['private' => ['billing' => '416']],
            $this->odorkor->id => ['private' => ['billing' => '108']],
        ]);

        $manager = $this->districtManager('DM001', $this->sowutuom);
        $ranking = app(RankingService::class)->rankingPeers($manager, '2026-07');
        $billing = $ranking['kpis']['billing'];

        foreach ($ranking['kpis'] as $board) {
            foreach ($board['rows'] as $row) {
                $this->assertSame(RankingService::COLUMNS, array_keys($row), 'name, actual, target, efficiency, rank (and whether it is you): nothing else');
            }
        }

        $this->assertSame(['Amasaman District', 'Odorkor', 'Sowutuom', 'Darkuman/ Gbawe District'], array_column($billing['rows'], 'name'));
        $this->assertSame([1, 1, 3, null], array_column($billing['rows'], 'rank'), 'ties share a rank; no target, no rank');
        $this->assertSame(21600, $billing['rows'][0]['actual'], 'a district user sees the actual figures of every peer');
        $this->assertTrue($billing['rows'][2]['is_you']);
        $this->assertSame('You are 3rd of 3 on billing.', $billing['sentence']);
        $this->assertSame(1, $billing['unranked']);
        $this->assertStringNotContainsString('100000000001', json_encode($ranking), 'rankings never touch customer data');

        Livewire::actingAs($manager)->test(Rankings::class)
            ->assertSee('Where you stand')
            ->assertSee('You are 3rd of 3 on billing.')
            ->assertSee('Odorkor');

        $this->actingAs($rcom)->get(route('commercial.export', ['report' => 'rankings', 'format' => 'xlsx', 'month' => '2026-07']))->assertOk();
    }

    public function test_trends_need_three_months(): void
    {
        $rcom = $this->rcom();
        $trends = app(TrendService::class);

        $this->publishMonth($this->sampleMonth('May-2026 - May-2026'));
        $this->publishMonth($this->sampleMonth('June-2026 - June-2026'));
        $this->assertFalse($trends->trends($rcom, '2026-06', 'private')['enough']);

        Livewire::actingAs($rcom)->test(Trends::class)->assertSee('Upload more months to see trends');

        $this->publishMonth($this->sampleMonth()->route('AMASAMAN', '4602', [BillingWorkbook::customer('100000000009', ['meter_status' => 'F', 'bill_status' => 'ESTIMATED'])]));
        $july = $trends->trends($rcom, '2026-07', 'private');

        $this->assertTrue($july['enough']);
        $this->assertSame(3, $july['months']);
        // Private billing: 216 + 208 + 108 = GH¢ 532 in May and June, GH¢ 640 in July.
        $this->assertSame(64000, $july['headline']['billing']['now']);
        $this->assertSame(20.3, $july['headline']['billing']['change']);
        $this->assertNull($july['headline']['billing']['average_3m'], 'needs three months before it');
        $this->assertNull($july['headline']['billing']['last_year'], 'July 2025 was never uploaded');
        $this->assertSame(53200 + 53200 + 64000, $july['headline']['billing']['ytd']);

        $faulty = collect($july['meters'])->firstWhere('code', 'F');
        $this->assertSame(1, $faulty['accounts']);
        $this->assertSame(1, $faulty['estimated']);
        $this->assertSame(1, collect($july['quality']['rows'])->firstWhere('key', 'estimate_system')['customers'], 'ESTIMATED is the system-generated estimate, whatever the meter says');
        $this->assertSame('611', $july['categories'][0]['category']);

        Livewire::actingAs($rcom)->test(Trends::class)->assertSee('Meter health')->assertDontSee('Upload more months');
    }

    public function test_the_prune_command_honours_the_retention_setting(): void
    {
        $rcom = $this->rcom();
        $old = $this->publishMonth($this->sampleMonth('March-2023 - March-2023'));
        $recent = $this->publishMonth($this->sampleMonth());
        $pending = $this->upload($rcom, $this->sampleMonth('June-2026 - June-2026'));
        DB::table('com_uploads')->where('id', $pending->id)->update(['processed_at' => now()->subDays(8)]);
        Storage::disk('local')->put('com-uploads/left-over.xlsx', 'x');
        touch(Storage::disk('local')->path('com-uploads/left-over.xlsx'), now()->subHours(30)->getTimestamp());

        config(['gwl.commercial_customer_months_keep' => 36]);
        $this->artisan('commercial:prune-customers')->assertSuccessful();

        $this->assertSame(0, ComCustomerMonth::query()->where('upload_id', $old->id)->count(), 'March 2023 is older than 36 months');
        $this->assertGreaterThan(0, ComRouteFact::query()->where('upload_id', $old->id)->count(), 'the monthly figures stay');
        $this->assertNotNull($old->fresh()->customers_purged_at);
        $this->assertSame(5, ComCustomerMonth::query()->where('upload_id', $recent->id)->count());
        $this->assertSame(ComUpload::DISCARDED, $pending->fresh()->status, 'unpublished for more than 7 days');
        $this->assertSame(0, ComCustomerMonth::query()->where('upload_id', $pending->id)->count());
        Storage::disk('local')->assertMissing('com-uploads/left-over.xlsx');

        config(['gwl.commercial_customer_months_keep' => 1]);
        $this->artisan('commercial:prune-customers')->assertSuccessful();
        $this->assertSame(0, ComCustomerMonth::query()->where('upload_id', $recent->id)->count(), 'a shorter setting removes more');
    }
}
