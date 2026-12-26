<?php

namespace Tests\Feature;

use App\Models\Import;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * "What will this file do?" before it does anything: new, already known, repeated inside the file, and rows that cannot be taken with
 * a reason code. Writes nothing. Synthetic data only; two workspaces, and one never counts the other's people as known.
 */
class ImportPreviewTest extends TestCase
{
    use RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->a = $this->provisionTenant('Preview Alpha');
        $this->b = $this->provisionTenant('Preview Beta');
    }

    private function upload(array $t, string $csv): string
    {
        return $this->actingAs($t['admin'])->post('/api/v1/imports', ['file' => UploadedFile::fake()->createWithContent('synthetic.csv', $csv)])->json('data.import.id');
    }

    private function preview(array $t, string $id)
    {
        return $this->actingAs($t['admin'])->postJson("/api/v1/imports/{$id}/preview", ['mapping' => ['name' => 'full_name', 'mobile' => 'phone', 'mail' => 'email']]);
    }

    public function test_the_preview_counts_new_known_repeated_and_failed_rows_and_writes_nothing(): void
    {
        $this->asTenant($this->a['tenant'], fn () => Lead::create(['full_name' => 'Known', 'phone_normalized' => '+966512345678']));
        // The other workspace knows the same number: it must not make this file's row look known here.
        $this->asTenant($this->b['tenant'], fn () => Lead::create(['full_name' => 'Theirs', 'phone_normalized' => '+966512345679']));

        $csv = "name,mobile,mail\n"
            ."Known again,٠٥١٢٣٤٥٦٧٨,\n"        // known here, written in Arabic-Indic digits
            ."Fresh,0512345679,\n"                // new here (known only in the other workspace)
            ."Fresh twice,+966 51 234 5679,\n"    // the same person again inside the file
            .'Nobody,,'."\n"                      // no phone, no email
            ."Bad phone,12,\n"                    // cannot be parsed
            ."Mail only,,someone@example.com\n";  // new, by email

        $leadsBefore = Lead::withoutGlobalScopes()->count();
        $importsBefore = DB::table('import_rows')->count();
        $id = $this->upload($this->a, $csv);

        $p = $this->preview($this->a, $id)->assertOk()->json('data.preview');

        $this->assertSame(6, $p['total']);
        $this->assertSame(2, $p['new']);
        $this->assertSame(1, $p['duplicates']);
        $this->assertSame(1, $p['in_file_duplicates']);
        $this->assertSame(2, $p['failed']);
        $this->assertSame(['no_contact' => 1, 'phone_invalid' => 1], $p['reasons']);
        $this->assertSame([['row' => 5, 'reason' => 'no_contact'], ['row' => 6, 'reason' => 'phone_invalid']], $p['failed_rows']);
        $this->assertSame($p['total'], $p['new'] + $p['duplicates'] + $p['in_file_duplicates'] + $p['failed']);

        // Nothing written: no lead, no import row, and the import is still waiting to be started.
        $this->assertSame($leadsBefore, Lead::withoutGlobalScopes()->count());
        $this->assertSame($importsBefore, DB::table('import_rows')->count());
        $this->assertNotSame(Import::COMPLETED, Import::withoutGlobalScopes()->first()->status);
        $this->assertNotSame(Import::PROCESSING, Import::withoutGlobalScopes()->first()->status);
    }

    public function test_a_stranger_cannot_preview_anothers_file(): void
    {
        $id = $this->upload($this->a, "name,mobile,mail\nX,0512345600,\n");
        $this->preview($this->b, $id)->assertNotFound();
    }

    public function test_the_preview_and_the_real_import_agree_on_the_same_file(): void
    {
        $csv = "name,mobile,mail\nOne,0512345601,\nOne again,966512345601,\nTwo,0512345602,\nNobody,,\n";
        $id = $this->upload($this->a, $csv);
        $p = $this->preview($this->a, $id)->assertOk()->json('data.preview');

        $this->actingAs($this->a['admin'])->postJson("/api/v1/imports/{$id}/process", ['mapping' => ['name' => 'full_name', 'mobile' => 'phone', 'mail' => 'email']])->assertOk();
        $import = Import::withoutGlobalScopes()->first();

        $this->assertSame($p['new'], $import->imported_rows);
        $this->assertSame($p['failed'], $import->failed_rows);
        $this->assertSame($p['duplicates'] + $p['in_file_duplicates'], $import->duplicate_rows);
    }
}
