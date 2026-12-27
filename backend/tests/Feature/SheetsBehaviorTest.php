<?php

namespace Tests\Feature;

use App\Domain\Sheets\SheetImporter;
use App\Enums\IntegrationProvider;
use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadFeedUpdate;
use App\Events\LeadLost;
use App\Events\LeadOutcomeRecorded;
use App\Events\LeadQualified;
use App\Events\LeadReplied;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Events\LeadWon;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\SheetSource;
use App\Models\SheetSyncRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What a Google Sheet does over time, with a fake that answers like Google does:
 * the range asked for decides the rows returned, and the sheet can change between runs.
 * Synthetic rows only; nothing here reads a real sheet.
 *
 * The cases are the ones that lose a customer without saying so: a row deleted above the
 * place we stopped, a header somebody renamed, an edited row, a run repeated.
 */
class SheetsBehaviorTest extends TestCase
{
    use RefreshDatabase;

    private const HEAD = ['الاسم', 'الجوال', 'المدينة'];

    /** @var array<string, array<int, array<int, string>>> spreadsheet id => rows, header first */
    private array $sheets = [];

    private function connect(array $tenantSet, string $spreadsheet, array $mapping = ['full_name' => 'الاسم', 'phone' => 'الجوال', 'city' => 'المدينة']): SheetSource
    {
        config(['integrations.google_sheets.client_id' => 'c', 'integrations.google_sheets.client_secret' => 's']);

        return $this->asTenant($tenantSet['tenant'], function () use ($spreadsheet, $mapping) {
            $connection = Integration::create([
                'provider' => IntegrationProvider::GoogleSheets->value,
                'name' => 'Google Sheets '.$spreadsheet,
                'status' => Integration::CONNECTED,
                'credentials' => ['access_token' => 'at', 'refresh_token' => 'rt', 'expires_at' => now()->addHour()->toIso8601String()],
                'is_active' => true,
            ]);

            return SheetSource::create([
                'integration_id' => $connection->id,
                'spreadsheet_id' => $spreadsheet,
                'spreadsheet_name' => 'اختبار',
                'sheet_name' => 'Leads',
                'header_row' => 1,
                'mapping' => $mapping,
                'defaults' => ['platform' => 'meta', 'campaign_name' => 'حملة'],
            ]);
        });
    }

    private function fakeGoogle(): void
    {
        // PHP 8.3 locally cannot build the readonly lead events; CI runs 8.4. Faking only those classes keeps model uuids working.
        Event::fake([LeadAssigned::class, LeadCreated::class, LeadFeedUpdate::class, LeadLost::class, LeadOutcomeRecorded::class,
            LeadQualified::class, LeadReplied::class, LeadSignal::class, LeadStageChanged::class, LeadWon::class]);

        Http::fake([
            'sheets.googleapis.com/v4/spreadsheets/*' => function ($request) {
                $url = urldecode($request->url());
                preg_match('#spreadsheets/([^/]+)/values/.*!(\d+):(\d+)#', $url, $m);
                $rows = $this->sheets[$m[1]] ?? [];
                $slice = array_slice($rows, (int) $m[2] - 1, (int) $m[3] - (int) $m[2] + 1);

                return Http::response(['values' => array_values($slice)], 200);
            },
        ]);
    }

    private function sync(array $tenantSet, SheetSource $source): SheetSyncRun
    {
        return $this->asTenant($tenantSet['tenant'], fn () => app(SheetImporter::class)->sync($source->fresh(), $tenantSet['tenant']));
    }

    private function leads(array $tenantSet)
    {
        return $this->asTenant($tenantSet['tenant'], fn () => Lead::query()->orderBy('id')->get());
    }

    public function test_new_rows_become_one_lead_each_and_a_repeated_run_changes_nothing(): void
    {
        $a = $this->provisionTenant('A');
        $b = $this->provisionTenant('B');
        $sa = $this->connect($a, 'sheet-a');
        $this->connect($b, 'sheet-b');
        $this->sheets['sheet-a'] = [self::HEAD, ['أحمد', '0551110001', 'الرياض'], ['سارة', '0551110002', 'جدة']];
        $this->sheets['sheet-b'] = [self::HEAD, ['غريب', '0559990009', 'الدمام']];
        $this->fakeGoogle();

        $first = $this->sync($a, $sa);
        $again = $this->sync($a, $sa);

        $this->assertSame(2, $first->imported);
        $this->assertSame(0, $again->imported);
        $this->assertCount(2, $this->leads($a));
        $this->assertCount(0, $this->leads($b), 'the other workspace is untouched');
    }

    public function test_one_number_written_five_ways_in_the_sheet_is_one_lead(): void
    {
        $a = $this->provisionTenant('A');
        $sa = $this->connect($a, 'sheet-a');
        $this->sheets['sheet-a'] = [self::HEAD,
            ['أحمد', '0512345678', 'الرياض'],
            ['أحمد', '512345678', 'الرياض'],
            ['أحمد', '966512345678', 'الرياض'],
            ['أحمد', '+966 51 234 5678', 'الرياض'],
            ['أحمد', '٠٥١٢٣٤٥٦٧٨', 'الرياض'],
        ];
        $this->fakeGoogle();

        $run = $this->sync($a, $sa);

        $this->assertCount(1, $this->leads($a));
        $this->assertSame(1, $run->imported);
        $this->assertSame(4, $run->duplicates);
    }

    public function test_editing_a_row_that_was_read_does_not_duplicate_the_lead(): void
    {
        $a = $this->provisionTenant('A');
        $sa = $this->connect($a, 'sheet-a');
        $this->sheets['sheet-a'] = [self::HEAD, ['أحمد', '0551110001', 'الرياض'], ['سارة', '0551110002', 'جدة']];
        $this->fakeGoogle();
        $this->sync($a, $sa);

        $this->sheets['sheet-a'][1] = ['أحمد الحربي', '0551110001', 'مكة'];
        $this->sync($a, $sa);

        $this->assertCount(2, $this->leads($a));
    }

    public function test_deleting_a_row_in_the_sheet_does_not_delete_the_lead(): void
    {
        $a = $this->provisionTenant('A');
        $sa = $this->connect($a, 'sheet-a');
        $this->sheets['sheet-a'] = [self::HEAD, ['أحمد', '0551110001', 'الرياض'], ['سارة', '0551110002', 'جدة']];
        $this->fakeGoogle();
        $this->sync($a, $sa);

        array_splice($this->sheets['sheet-a'], 1, 1);
        $this->sync($a, $sa);

        $this->assertCount(2, $this->leads($a));
    }

    public function test_a_row_deleted_above_the_cursor_does_not_hide_the_rows_that_come_after(): void
    {
        $a = $this->provisionTenant('A');
        $sa = $this->connect($a, 'sheet-a');
        $this->sheets['sheet-a'] = [self::HEAD,
            ['أحمد', '0551110001', 'الرياض'],
            ['سارة', '0551110002', 'جدة'],
            ['خالد', '0551110003', 'الدمام'],
        ];
        $this->fakeGoogle();
        $this->sync($a, $sa);

        // Somebody deletes row 2, then two new customers are added: they sit at rows 4 and 5,
        // and the old cursor (row 4) would skip the first of them.
        array_splice($this->sheets['sheet-a'], 1, 1);
        $this->sheets['sheet-a'][] = ['نورة', '0551110004', 'الخبر'];
        $this->sheets['sheet-a'][] = ['فهد', '0551110005', 'أبها'];
        $this->sync($a, $sa);

        $phones = $this->leads($a)->pluck('phone')->sort()->values()->all();
        $this->assertCount(5, $phones, 'every customer in the sheet, none skipped, none doubled');
    }

    public function test_a_renamed_phone_column_is_a_named_error_and_loses_nothing(): void
    {
        $a = $this->provisionTenant('A');
        $sa = $this->connect($a, 'sheet-a');
        $this->sheets['sheet-a'] = [self::HEAD, ['أحمد', '0551110001', 'الرياض']];
        $this->fakeGoogle();
        $this->sync($a, $sa);

        // The column a person chose by hand is renamed; the sheet still has an email column, so it could make leads.
        $choice = ['full_name' => 'الاسم', 'phone' => 'الجوال', 'email' => 'البريد'];
        $this->sheets['sheet-a'] = [['الاسم', 'ملاحظة', 'البريد'], ['أحمد', '0551110001', 'a@example.test'], ['سارة', '0551110002', 's@example.test']];
        $sa->fresh()->update(['mapping' => $choice, 'mapping_overrides' => $choice, 'mapping_meta' => null]);
        $run = $this->sync($a, $sa);

        $this->assertSame('mapped_column_missing', $run->error);
        $this->assertSame(0, $run->failed, 'rows are not rejected one by one for a column that is gone');
        $this->assertSame($run->cursor_before, $run->cursor_after, 'the cursor stays, so nothing is skipped when the column is fixed');
        $this->assertSame('الجوال', $run->failures[0]['reason'], 'the missing header is named');
        $this->assertSame('mapped_column_missing', $sa->fresh()->last_error);
        $this->assertCount(1, $this->leads($a));

        // Put right, the run picks up from where it stopped and nothing was lost.
        $sa->fresh()->update(['mapping' => ['full_name' => 'الاسم', 'phone' => 'ملاحظة', 'email' => 'البريد'], 'mapping_overrides' => ['full_name' => 'الاسم', 'phone' => 'ملاحظة', 'email' => 'البريد']]);
        $fixed = $this->sync($a, $sa);

        $this->assertNull($fixed->error);
        $this->assertCount(2, $this->leads($a));
    }

    public function test_a_sheet_whose_contact_column_is_renamed_to_something_unrecognisable_is_refused_whole_and_keeps_the_cursor(): void
    {
        $a = $this->provisionTenant('A');
        $sa = $this->connect($a, 'sheet-a');
        $this->sheets['sheet-a'] = [self::HEAD, ['أحمد', '0551110001', 'الرياض']];
        $this->fakeGoogle();
        $this->sync($a, $sa);

        $this->sheets['sheet-a'] = [['الاسم', 'ملاحظة', 'المدينة'], ['أحمد', 'اتصل لاحقًا', 'الرياض'], ['سارة', 'مهتمة', 'جدة']];
        $run = $this->sync($a, $sa);

        $this->assertContains($run->error, ['no_contact_column', 'mapped_column_missing']);
        $this->assertSame(0, $run->failed);
        $this->assertSame($run->cursor_before, $run->cursor_after);
        $this->assertCount(1, $this->leads($a));
    }

    public function test_rejected_rows_are_counted_with_their_row_and_reason(): void
    {
        $a = $this->provisionTenant('A');
        $sa = $this->connect($a, 'sheet-a');
        $this->sheets['sheet-a'] = [self::HEAD, ['أحمد', '0551110001', 'الرياض'], ['بدون رقم', '', 'جدة'], ['رقم خاطئ', 'abc', 'الدمام'], ['سارة', '0551110002', 'مكة']];
        $this->fakeGoogle();

        $run = $this->sync($a, $sa);

        $this->assertSame(2, $run->imported);
        $this->assertSame(2, $run->failed);
        $this->assertSame([3, 4], array_column($run->failures, 'row'));
        $this->assertNotEmpty(array_filter(array_column($run->failures, 'reason')));
    }
}
