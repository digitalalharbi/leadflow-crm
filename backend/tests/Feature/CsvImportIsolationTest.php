<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** An uploaded file belongs to its workspace: another workspace cannot process it, read it, or create leads from it. */
class CsvImportIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_another_workspace_cannot_process_or_read_an_import_it_did_not_upload(): void
    {
        Storage::fake('local');
        $a = $this->provisionTenant('Csv Iso A');
        $b = $this->provisionTenant('Csv Iso B');
        $id = $this->actingAs($a['admin'])->post('/api/v1/imports', ['file' => UploadedFile::fake()->createWithContent('l.csv', "name,mobile\nفهد,0512345678\n")])->json('data.import.id');

        $this->actingAs($b['admin'])->postJson("/api/v1/imports/{$id}/process", ['mapping' => ['name' => 'full_name', 'mobile' => 'phone']])->assertNotFound();
        $this->actingAs($b['admin'])->getJson("/api/v1/imports/{$id}")->assertNotFound();

        $this->assertSame(0, Lead::withoutGlobalScopes()->count());
    }
}
