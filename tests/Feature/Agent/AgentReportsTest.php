<?php

namespace Tests\Feature\Agent;

use App\Models\AgentFile;
use App\Models\AgentRun;
use App\Models\User;
use App\Services\Agent\Reports\AgentReportService;
use App\Services\Agent\Reports\Mask;
use App\Services\Agent\Reports\PdfReportRenderer;
use App\Services\Agent\Reports\SafeText;
use App\Services\Commercial\Agent\CommercialAgentModule;
use DateTimeImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Agent\FakeAgentGateway;
use Tests\Support\Commercial\BillingWorkbook;

/**
 * Report files (docs/24-agent-platform.md, Reports): the spec allowlist and caps, slots filled by the server in the person's
 * reach, customer details only in the file (named for holders of commercial.view_customer_details, masked otherwise), a
 * one-use owner-only signed download, expiry and prune, and one audit row per file without any text, figure or name.
 */
class AgentReportsTest extends AgentTestCase
{
    private const SENTINEL_NAME = 'Sentinelname Efua Ampofo';

    private const SENTINEL_ACCOUNT = '777000111222';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->switchOn();
        $this->publishMonth($this->month('June-2026 - June-2026', 'Jun-2026'));
        $this->publishMonth($this->month('July-2026 - July-2026', 'Jul-2026'));
    }

    public function test_the_spec_is_checked_against_the_allowlist_and_the_caps(): void
    {
        $bad = [
            'unknown slot' => $this->spec([['slot' => 'table.all_customers']]),
            'unknown argument' => $this->spec([['slot' => 'kpi.cards', 'arguments' => ['account_no' => '1']]]),
            'unknown field' => $this->spec([['slot' => 'kpi.cards', 'html' => '<b>x</b>']]),
            'over the cap' => $this->spec([['slot' => 'table.top_private_debtors', 'arguments' => ['n' => 500]]]),
            'text and slot' => $this->spec([['text' => 'Hello', 'slot' => 'kpi.cards']]),
            'too many sections' => ['title' => 'T', 'sections' => array_fill(0, 13, ['heading' => 'H', 'blocks' => [['text' => 'x']]])],
            'district outside the reach' => $this->spec([['slot' => 'kpi.cards', 'arguments' => ['district_id' => $this->darkuman->id]]]),
        ];

        $this->gateway->reply(FakeAgentGateway::tools(...array_map(fn ($spec) => ['prepare_report', $spec], array_values($bad))), FakeAgentGateway::text('Done.'));
        $run = $this->ask($this->districtManager('DM001', $this->amasaman), 'Make me a report');

        $this->assertSame(AgentRun::DONE, $run->status);
        $results = array_values($this->gateway->toolResults());
        $this->assertCount(count($bad), $results);

        foreach (array_keys($bad) as $i => $case) {
            $this->assertSame('invalid_spec', $results[$i]['status'], $case);
            $this->assertNotEmpty($results[$i]['problems'], $case);
        }

        // A district manager may not use the region-only chart: it is not even offered.
        $schema = collect($this->gateway->requests[0]['tools'])->firstWhere('name', 'prepare_report')['input_schema'];
        $this->assertNotContains('chart.efficiency_by_district', $schema['properties']['sections']['items']['properties']['blocks']['items']['properties']['slot']['enum']);
        $this->assertSame(0, AgentFile::query()->count());
    }

    public function test_a_report_is_previewed_then_made_by_its_owner_with_the_names_and_one_audit_row(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message.' '.json_encode($event->context);
        });
        $rcom = $this->rcom();

        $this->gateway->reply(FakeAgentGateway::tools(['prepare_report', $this->fullSpec()]), FakeAgentGateway::text('Your report is ready to create.'));
        $run = $this->ask($rcom, 'Prepare the July report');

        $this->assertSame(AgentRun::DONE, $run->status);
        $result = array_values($this->gateway->toolResults())[0];
        $this->assertSame('preview_ready', $result['status'], json_encode($result));
        $this->assertSame(['heading', 'blocks'], array_keys($result['outline'][0]));
        $debtors = collect($result['outline'])->pluck('blocks')->flatten(1)->firstWhere('slot', 'table.top_private_debtors');
        $this->assertSame(2, $debtors['rows']);

        $file = AgentFile::query()->sole();
        $this->assertSame(AgentFile::PREVIEW, $file->status);
        $this->assertNotNull($file->message_id, 'the preview is attached to the assistant\'s message');

        $made = app(AgentReportService::class)->generate($rcom, $file->id);
        $this->assertSame(AgentFile::READY, $made->status);
        Storage::disk('local')->assertExists($made->path);
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($made->path));

        // The file shows the debtors by name to a holder of commercial.view_customer_details.
        $html = $this->html($rcom, $file);
        $this->assertStringContainsString(self::SENTINEL_NAME, $html);
        $this->assertStringContainsString(self::SENTINEL_ACCOUNT, $html);
        $this->assertStringContainsString('Indicative, not a target.', $html);

        $audit = DB::table('audit_logs')->where('action', 'agent_file_prepared')->get();
        $this->assertCount(1, $audit);
        $metadata = json_decode($audit[0]->metadata, true);
        $this->assertSame('commercial', $metadata['module']);
        $this->assertSame('pdf', $metadata['format']);
        $this->assertContains('table.top_private_debtors', $metadata['slots']);
        $this->assertTrue($metadata['customer_rows']);

        $stores = [
            'request bodies' => $this->gateway->bodies(),
            'agent tables' => json_encode([DB::table('agent_messages')->get(), DB::table('agent_runs')->get(), DB::table('agent_files')->get()]),
            'decrypted spec and preview' => json_encode([$file->fresh()->spec, $file->fresh()->preview]),
            'audit rows' => json_encode(DB::table('audit_logs')->get()),
            'log lines' => implode("\n", $logged),
        ];

        foreach ($stores as $where => $text) {
            foreach ([self::SENTINEL_NAME, 'Sentinelname', self::SENTINEL_ACCOUNT] as $sentinel) {
                $this->assertStringNotContainsString($sentinel, $text, $sentinel.' reached the '.$where);
            }
        }

        $this->assertStringNotContainsString('July in review', json_encode($audit), 'no title or text in the audit row');
    }

    public function test_without_the_customer_details_permission_debtors_are_masked(): void
    {
        $manager = $this->districtManager('DM001', $this->amasaman);
        $permission = DB::table('permissions')->where('name', 'commercial.view_customer_details')->value('id');
        $this->assertNotNull($permission, 'the permission is seeded');
        DB::table('role_permissions')->where('permission_id', $permission)
            ->whereIn('role_id', DB::table('roles')->where('name', 'district_manager')->pluck('id'))->delete();
        $manager = $manager->fresh();

        $this->gateway->reply(FakeAgentGateway::tools(['prepare_report', $this->spec([['slot' => 'table.top_private_debtors', 'arguments' => ['month' => '2026-07']]])]), FakeAgentGateway::text('Ready.'));
        $this->ask($manager, 'List my debtors in a file');

        $html = $this->html($manager, AgentFile::query()->sole());
        $this->assertStringNotContainsString('Sentinelname', $html);
        $this->assertStringNotContainsString(self::SENTINEL_ACCOUNT, $html);
        $this->assertStringContainsString('S. E. A.', $html);
        $this->assertStringContainsString(e(Mask::account(self::SENTINEL_ACCOUNT)), $html);
        $this->assertStringContainsString('Names are shown as initials', $html);
    }

    public function test_the_download_is_signed_owner_only_one_use_and_ends_with_the_switch_or_the_ttl(): void
    {
        $rcom = $this->rcom();
        $file = $this->madeFile($rcom);
        $url = app(AgentReportService::class)->downloadUrl($file);

        // Someone else with the same link: as if there were no such file.
        $this->actingAs($this->officer())->get($url)->assertNotFound();
        // A link that was changed: refused by the signature.
        $this->actingAs($rcom)->get($url.'x')->assertForbidden();

        $response = $this->actingAs($rcom)->get($url);
        $response->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        Storage::disk('local')->assertMissing($file->path);

        $this->actingAs($rcom)->get($url)->assertStatus(410);

        // Switched off: no download, even with a good link.
        $other = $this->madeFile($rcom);
        $otherUrl = app(AgentReportService::class)->downloadUrl($other);
        $this->switches(['commercial' => false]);
        $this->actingAs($rcom)->get($otherUrl)->assertForbidden();
        $this->switchOn();

        // Past the TTL: the link has ended and agent:prune removes the file, even with the master switch off.
        $this->travel(AgentReportService::ttlMinutes() + 1)->minutes();
        $this->actingAs($rcom)->get($otherUrl)->assertForbidden();
        $this->switches(['global' => false]);
        $this->artisan('agent:prune')->assertSuccessful();
        Storage::disk('local')->assertMissing($other->path);
        $this->assertSame(AgentFile::EXPIRED, $other->fresh()->status);
    }

    public function test_a_preview_cannot_be_made_by_someone_else_or_when_switched_off(): void
    {
        $rcom = $this->rcom();
        $this->gateway->reply(FakeAgentGateway::tools(['prepare_report', $this->spec([['slot' => 'kpi.cards']])]), FakeAgentGateway::text('Ready.'));
        $this->ask($rcom, 'Key figures in a file');
        $file = AgentFile::query()->sole();

        try {
            app(AgentReportService::class)->generate($this->officer(), $file->id);
            $this->fail('someone else made the file');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        $this->switches(['global' => false]);

        try {
            app(AgentReportService::class)->generate($rcom, $file->id);
            $this->fail('made while switched off');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertSame(AgentFile::PREVIEW, $file->fresh()->status);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'agent_file_prepared')->count());
    }

    public function test_numbers_typed_into_the_text_are_warned_about_and_personal_looking_text_is_removed(): void
    {
        $spec = $this->spec([
            ['text' => 'Billing reached GH¢ 99,999.99 this month. Call 0244123456 or mail someone@example.com about account 777000111222. <script>x</script>'],
            ['slot' => 'kpi.cards', 'arguments' => ['month' => '2026-07']],
        ]);
        $this->gateway->reply(FakeAgentGateway::tools(['prepare_report', $spec]), FakeAgentGateway::text('Ready.'));
        $this->ask($this->rcom(), 'A short report');

        $result = array_values($this->gateway->toolResults())[0];
        $this->assertSame('preview_ready', $result['status']);
        $this->assertCount(1, $result['warnings']);
        $this->assertStringContainsString('99,999.99', $result['warnings'][0]);

        $text = AgentFile::query()->sole()->spec['sections'][0]['blocks'][0]['text'];
        $this->assertStringNotContainsString('0244123456', $text);
        $this->assertStringNotContainsString('someone@example.com', $text);
        $this->assertStringNotContainsString('777000111222', $text);
        $this->assertStringNotContainsString('<script>', $text);
        $this->assertStringContainsString(SafeText::REMOVED, $text);
    }

    public function test_slots_follow_the_reach_of_the_person(): void
    {
        $manager = $this->districtManager('DM001', $this->amasaman);
        $module = app(CommercialAgentModule::class);
        $slots = app(AgentReportService::class)->slotsFor($module, $manager);

        $this->assertArrayNotHasKey('chart.efficiency_by_district', $slots, 'region only');
        $this->assertArrayHasKey('table.district_kpis', $slots);

        $table = $slots['table.district_kpis']->resolve($manager, ['month' => '2026-07']);
        $this->assertSame([$this->amasaman->district_name], array_column($table['rows'], 0), 'a district user gets their own district only');

        $this->expectException(HttpException::class);
        $slots['kpi.cards']->resolve($manager, ['district_id' => $this->darkuman->id]);
    }

    // ------------------------------------------------------------------ helpers

    private function spec(array $blocks, string $title = 'July in review'): array
    {
        return ['title' => $title, 'format' => 'pdf', 'sections' => [['heading' => 'Overview', 'blocks' => $blocks]]];
    }

    private function fullSpec(): array
    {
        return [
            'title' => 'July in review',
            'sections' => [
                ['heading' => 'Overview', 'blocks' => [
                    ['text' => 'A summary of July for the region.'],
                    ['slot' => 'kpi.cards', 'arguments' => ['month' => '2026-07']],
                    ['slot' => 'table.district_kpis', 'arguments' => ['month' => '2026-07', 'segment' => 'all']],
                    ['slot' => 'chart.efficiency_by_district', 'arguments' => ['month' => '2026-07', 'kpi' => 'collection']],
                    ['slot' => 'chart.billing_vs_collection', 'arguments' => ['months' => 6]],
                ]],
                ['heading' => 'Arrears', 'blocks' => [
                    ['slot' => 'chart.arrears_by_age', 'arguments' => ['month' => '2026-07']],
                    ['slot' => 'table.top_private_debtors', 'arguments' => ['month' => '2026-07', 'n' => 5, 'district_id' => $this->amasaman->id]],
                    ['slot' => 'table.category_breakdown', 'arguments' => ['month' => '2026-07']],
                    ['slot' => 'table.routes_needing_attention', 'arguments' => ['district_id' => $this->amasaman->id]],
                ]],
                ['heading' => 'Outlook', 'blocks' => [['slot' => 'table.forecast', 'arguments' => ['months_ahead' => 2]]]],
            ],
        ];
    }

    private function madeFile(User $user): AgentFile
    {
        $this->gateway->clear()->reply(FakeAgentGateway::tools(['prepare_report', $this->spec([['slot' => 'kpi.cards']])]), FakeAgentGateway::text('Ready.'));
        $this->ask($user, 'Key figures in a file');

        return app(AgentReportService::class)->generate($user, AgentFile::query()->latest('id')->firstOrFail()->id);
    }

    private function html(User $user, AgentFile $file): string
    {
        $document = app(AgentReportService::class)->document($user, app(CommercialAgentModule::class), $file->spec);
        $this->assertNotNull($document);

        return app(PdfReportRenderer::class)->html($document);
    }

    /** Two Private customers in Amasaman (one the sentinel), one in Sowutuom, one Government in Odorkor. */
    private function month(string $period, string $billMonth): BillingWorkbook
    {
        return BillingWorkbook::make()->period($period)
            ->route('AMASAMAN', '4601', [
                BillingWorkbook::customer(self::SENTINEL_ACCOUNT, ['account_name' => self::SENTINEL_NAME, 'paid_this_month' => 0, 'previous_balance' => 900, 'bill_month' => $billMonth, 'last_pay_date' => new DateTimeImmutable('2026-01-10')]),
                BillingWorkbook::customer('100000000002', ['bill_month' => $billMonth, 'previous_balance' => 50, 'paid_this_month' => 0]),
            ])
            ->route('SOWUTUOM', '4601', [
                BillingWorkbook::customer('200000000001', ['consume' => 20, 'water_charge' => 200, 'bill_month' => $billMonth]),
            ])
            ->route('ODORKOR', '2202', [
                BillingWorkbook::customer('300000000001', ['service_category' => '620', 'paid_this_month' => 300, 'bill_month' => $billMonth]),
            ]);
    }
}
