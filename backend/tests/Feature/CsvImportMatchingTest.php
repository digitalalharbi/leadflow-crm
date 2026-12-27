<?php

namespace Tests\Feature;

use App\Events\LeadAssigned;
use App\Events\LeadCreated;
use App\Events\LeadQualified;
use App\Events\LeadReplied;
use App\Events\LeadSignal;
use App\Events\LeadStageChanged;
use App\Models\Import;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A CSV row for a number we already hold, written any of the five ways, joins that lead; another workspace's lead is never touched. */
class CsvImportMatchingTest extends TestCase
{
    use RefreshDatabase;

    private function importCsv(array $t, string $csv): Import
    {
        $id = $this->actingAs($t['admin'])->post('/api/v1/imports', ['file' => UploadedFile::fake()->createWithContent('l.csv', $csv)])->json('data.import.id');
        $this->actingAs($t['admin'])->postJson("/api/v1/imports/{$id}/process", ['mapping' => ['name' => 'full_name', 'mobile' => 'phone']])->assertOk();

        return Import::withoutGlobalScopes()->where('uuid', $id)->firstOrFail();
    }

    public function test_the_five_ways_of_writing_a_number_are_the_lead_we_already_hold_and_never_another_workspaces(): void
    {
        Storage::fake('local');
        // Matching is what is proved here, not the listeners a returning lead wakes.
        Event::fake([LeadAssigned::class, LeadCreated::class, LeadReplied::class, LeadSignal::class, LeadStageChanged::class, LeadQualified::class]);
        $a = $this->provisionTenant('Csv A');
        $b = $this->provisionTenant('Csv B');
        $this->importCsv($b, "name,mobile\nعميل ب,0512345678\n");
        $this->importCsv($a, "name,mobile\nعميل أ,0512345678\n");

        $import = $this->importCsv($a, "name,mobile\nأ١,512345678\nأ٢,966512345678\nأ٣,+966 51 234 5678\nأ٤,٠٥١٢٣٤٥٦٧٨\nأ٥,0512345678\n");

        $this->assertSame(0, $import->imported_rows);
        $this->assertSame(5, $import->duplicate_rows);
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $a['tenant']->id)->count());
        $this->assertSame(1, Lead::withoutGlobalScopes()->where('tenant_id', $b['tenant']->id)->count());
        $this->assertSame('عميل ب', Lead::withoutGlobalScopes()->where('tenant_id', $b['tenant']->id)->value('full_name'));
    }
}
