<?php

namespace Tests\Feature\Agent;

use App\Models\AgentFile;
use App\Models\User;
use App\Services\Agent\Reports\AgentReportService;
use App\Services\Agent\Reports\Mask;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Agent\FakeAgentGateway;
use Tests\Support\Commercial\BillingWorkbook;
use ZipArchive;

/**
 * Word and PowerPoint report files (docs/24-agent-platform.md, Reports): the same spec, slots, masking, file life and audit
 * as the PDF; each file is a valid package whose XML parts all parse, holds the debtor's name only for a holder of
 * commercial.view_customer_details, and escapes whatever the model wrote.
 */
class AgentReportFormatsTest extends AgentTestCase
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

    public function test_word_and_powerpoint_files_are_valid_and_name_debtors_for_a_holder(): void
    {
        foreach (['docx' => ['word/document.xml'], 'pptx' => ['ppt/presentation.xml', 'ppt/slides/slide1.xml', 'ppt/theme/theme1.xml']] as $format => $parts) {
            $rcom = $this->rcom();
            $xml = $this->made($rcom, $format, $parts);

            $this->assertStringContainsString(self::SENTINEL_NAME, $xml, $format);
            $this->assertStringContainsString(self::SENTINEL_ACCOUNT, $xml, $format);
            $this->assertStringContainsString('Indicative, not a target.', $xml, $format);
            $this->assertStringContainsString('Tom &amp; Jerry', $xml, $format.': the model\'s text is escaped');
            $this->assertStringNotContainsString('<b>', $xml, $format);
        }

        $this->assertSame(2, DB::table('audit_logs')->where('action', 'agent_file_prepared')->count());
        $this->assertEqualsCanonicalizing(['docx', 'pptx'], DB::table('audit_logs')->where('action', 'agent_file_prepared')->pluck('metadata')->map(fn ($m) => json_decode($m, true)['format'])->all());
    }

    public function test_without_the_details_permission_both_formats_are_masked(): void
    {
        $permission = DB::table('permissions')->where('name', 'commercial.view_customer_details')->value('id');
        DB::table('role_permissions')->where('permission_id', $permission)
            ->whereIn('role_id', DB::table('roles')->where('name', 'district_manager')->pluck('id'))->delete();
        $manager = $this->districtManager('DM001', $this->amasaman)->fresh();

        foreach (['docx' => ['word/document.xml'], 'pptx' => ['ppt/slides/slide1.xml']] as $format => $parts) {
            $xml = $this->made($manager, $format, $parts);

            $this->assertStringNotContainsString('Sentinelname', $xml, $format);
            $this->assertStringNotContainsString(self::SENTINEL_ACCOUNT, $xml, $format);
            $this->assertStringContainsString('S. E. A.', $xml, $format);
            $this->assertStringContainsString(Mask::account(self::SENTINEL_ACCOUNT), $xml, $format);
        }
    }

    public function test_the_download_gives_the_format_once(): void
    {
        $rcom = $this->rcom();
        $this->made($rcom, 'pptx', ['ppt/presentation.xml']);
        $file = AgentFile::query()->latest('id')->firstOrFail();

        $response = $this->actingAs($rcom)->get(app(AgentReportService::class)->downloadUrl($file));
        $response->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.presentationml.presentation', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('.pptx"', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('PK', $response->getContent());
        $this->actingAs($rcom)->get(app(AgentReportService::class)->downloadUrl($file->fresh()) ?? 'assistant/files/'.$file->id)->assertStatus(403);
    }

    /**
     * Prepares and makes a report in this format as the user and returns every XML part of the file, after checking that the
     * file is a zip, holds the expected parts, and that every XML part parses.
     */
    private function made(User $user, string $format, array $parts): string
    {
        $spec = ['title' => 'July in review', 'format' => $format, 'sections' => [
            ['heading' => 'Overview', 'blocks' => [
                ['text' => "Tom & Jerry <b>bold</b> notes.\nSecond line."],
                ['slot' => 'kpi.cards', 'arguments' => ['month' => '2026-07']],
                ['slot' => 'chart.billing_vs_collection', 'arguments' => ['months' => 6]],
            ]],
            ['heading' => 'Arrears', 'blocks' => [
                ['slot' => 'chart.arrears_by_age', 'arguments' => ['month' => '2026-07']],
                ['slot' => 'table.top_private_debtors', 'arguments' => ['month' => '2026-07', 'district_id' => $this->amasaman->id]],
                ['slot' => 'table.forecast', 'arguments' => ['months_ahead' => 1]],
            ]],
        ]];

        $this->gateway->clear()->reply(FakeAgentGateway::tools(['prepare_report', $spec]), FakeAgentGateway::text('Ready.'));
        $this->ask($user, 'A '.$format.' report please');
        $preview = AgentFile::query()->latest('id')->firstOrFail();
        $this->assertSame($format, $preview->format);

        $file = app(AgentReportService::class)->generate($user, $preview->id);
        $path = tempnam(sys_get_temp_dir(), 'agenttest');
        file_put_contents($path, Storage::disk('local')->get($file->path));

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true, $format.' is a zip');
        $this->assertNotFalse($zip->locateName('[Content_Types].xml'), $format);

        foreach ($parts as $part) {
            $this->assertNotFalse($zip->locateName($part), $format.' has '.$part);
        }

        $xml = '';

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);

            if (str_ends_with($name, '.xml') || str_ends_with($name, '.rels')) {
                $content = (string) $zip->getFromIndex($i);
                $this->assertNotFalse(@simplexml_load_string($content), $format.': '.$name.' is well-formed XML');
                $xml .= $content;
            }
        }

        if ($format === 'pptx' || $format === 'docx') {
            $this->assertTrue(collect(range(0, $zip->numFiles - 1))->contains(fn ($i) => str_ends_with($zip->getNameIndex($i), '.png')), $format.' carries the charts as PNG');
        }

        $zip->close();
        @unlink($path);

        return $xml;
    }

    /** Two Private customers in Amasaman (one the sentinel), one in Sowutuom. */
    private function month(string $period, string $billMonth): BillingWorkbook
    {
        return BillingWorkbook::make()->period($period)
            ->route('AMASAMAN', '4601', [
                BillingWorkbook::customer(self::SENTINEL_ACCOUNT, ['account_name' => self::SENTINEL_NAME, 'paid_this_month' => 0, 'previous_balance' => 900, 'bill_month' => $billMonth, 'last_pay_date' => new DateTimeImmutable('2026-01-10')]),
                BillingWorkbook::customer('100000000002', ['bill_month' => $billMonth, 'previous_balance' => 50, 'paid_this_month' => 0]),
            ])
            ->route('SOWUTUOM', '4601', [
                BillingWorkbook::customer('200000000001', ['consume' => 20, 'water_charge' => 200, 'bill_month' => $billMonth]),
            ]);
    }
}
