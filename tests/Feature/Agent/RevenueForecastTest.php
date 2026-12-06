<?php

namespace Tests\Feature\Agent;

use App\Models\ComUpload;
use App\Services\Commercial\Agent\Tools\GetForecast;
use App\Services\Commercial\RevenueForecastService;
use App\Services\Commercial\Vocabulary;
use DateTimeImmutable;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Commercial\BillingWorkbook;

/** RevenueForecastService (the only forecast), its tool and the back-test command. */
class RevenueForecastTest extends AgentTestCase
{
    public function test_below_the_minimum_there_is_no_forecast(): void
    {
        $this->months([1, 2, 3, 4, 5]);

        $result = $this->forecast();

        $this->assertSame('not_enough_history', $result['status']);
        $this->assertSame('not_enough_history', $result['kpis']['billing']['status']);
        $this->assertSame(6, $result['kpis']['billing']['needed']);
        $this->assertCount(5, $result['kpis']['billing']['months_used']);
        $this->assertSame([], $result['kpis']['billing']['points']);
        $this->assertSame(RevenueForecastService::INDICATIVE, $result['indicative']);
    }

    public function test_a_straight_line_is_continued_in_whole_pesewas_and_a_gap_keeps_its_spacing(): void
    {
        // January..July without April: billing grows by GH¢ 10 a month (water charge 100 + 10 x month, plus GH¢ 8 of charges).
        $this->months([1, 2, 3, 5, 6, 7]);

        $result = $this->forecast(horizon: 2);
        $billing = $result['kpis']['billing'];

        $this->assertSame('ok', $result['status']);
        $this->assertSame(['2026-04'], $billing['gaps'], 'April is a gap, not a zero');
        $this->assertNotContains('2026-04', $billing['months_used']);
        $this->assertSame(1000, $billing['slope_per_month']);
        $this->assertSame(0, $billing['typical_miss']);
        $this->assertSame([
            ['month' => '2026-08', 'forecast' => (100 + 80 + 8) * 100, 'low' => (100 + 80 + 8) * 100, 'high' => (100 + 80 + 8) * 100],
            ['month' => '2026-09', 'forecast' => (100 + 90 + 8) * 100, 'low' => (100 + 90 + 8) * 100, 'high' => (100 + 90 + 8) * 100],
        ], $billing['points']);

        foreach ($billing['points'] as $point) {
            $this->assertIsInt($point['forecast']);
            $this->assertIsInt($point['low']);
            $this->assertIsInt($point['high']);
        }
    }

    public function test_a_noisy_history_gives_a_range_and_a_partial_collection_month_is_left_out(): void
    {
        $this->months([1, 2, 3, 4, 5, 6, 7], noise: [0, 7, -5, 9, -8, 3, 0]);
        ComUpload::query()->where('period_month', 'like', '2026-03%')->update(['collection_partial' => true]);

        $result = $this->forecast(horizon: 1);
        $billing = $result['kpis']['billing'];
        $collection = $result['kpis']['collection'];

        $this->assertGreaterThan(0, $billing['typical_miss']);
        $this->assertLessThan($billing['points'][0]['forecast'], $billing['points'][0]['low']);
        $this->assertGreaterThan($billing['points'][0]['forecast'], $billing['points'][0]['high']);
        $this->assertContains('2026-03', $billing['months_used'], 'billing of a partial month is used');
        $this->assertNotContains('2026-03', $collection['months_used']);
        $this->assertSame('2026-03', $collection['months_excluded'][0]['month']);
        $this->assertStringContainsString('collection partial', $collection['months_excluded'][0]['reason']);
    }

    public function test_the_tool_says_indicative_and_follows_the_reach(): void
    {
        $this->switchOn();
        $this->months([1, 2, 3, 4, 5, 6, 7]);
        $manager = $this->districtManager('DM001', $this->amasaman);

        $result = app(GetForecast::class)->run($manager, ['months_ahead' => 2]);

        $this->assertSame('ok', $result['status']);
        $this->assertSame('Indicative, not a target.', $result['indicative']);
        $this->assertSame('August 2026', $result['billing']['forecast'][0]['month']);
        $this->assertStringStartsWith('GH¢ ', $result['billing']['forecast'][0]['forecast']);

        $this->expectException(HttpException::class);
        app(GetForecast::class)->run($manager, ['district_id' => $this->darkuman->id]);
    }

    public function test_the_backtest_command_runs(): void
    {
        $this->months([1, 2, 3, 4, 5, 6, 7, 8]);

        $this->artisan('commercial:forecast-backtest', ['region' => $this->accraWest->id])
            ->expectsOutputToContain('Inside range')
            ->expectsOutputToContain('Indicative, not a target.')
            ->assertSuccessful();

        $rows = app(RevenueForecastService::class)->backtest($this->accraWest->id, [$this->amasaman->id], Vocabulary::PRIVATE);
        $this->assertSame(['2026-07', '2026-08'], array_values(array_unique(array_column($rows, 'month'))));
        $this->assertSame(0.0, $rows[0]['error_percent'], 'a straight line is forecast exactly');
    }

    private function forecast(int $horizon = 3): array
    {
        return app(RevenueForecastService::class)->forecast($this->rcom(), Vocabulary::PRIVATE, $horizon);
    }

    /** One upload per month of 2026: one Amasaman customer whose water charge is 100 + 10 x month (+ noise). */
    private function months(array $months, array $noise = []): void
    {
        foreach ($months as $i => $m) {
            $name = (new DateTimeImmutable(sprintf('2026-%02d-01', $m)));
            $this->publishMonth(BillingWorkbook::make()->period($name->format('F-Y').' - '.$name->format('F-Y'))
                ->route('AMASAMAN', '4601', [
                    BillingWorkbook::customer('100000000001', [
                        'water_charge' => 100 + 10 * $m + ($noise[$i] ?? 0),
                        'paid_this_month' => 90 + 10 * $m,
                        'bill_month' => $name->format('M-Y'),
                        'last_pay_date' => $name->modify('+14 days'),
                        'last_read_date' => $name->modify('+19 days'),
                        'last_act_date' => $name->modify('+19 days'),
                    ]),
                ]));
        }
    }
}
