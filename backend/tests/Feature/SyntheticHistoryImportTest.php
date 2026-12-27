<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Historical import on synthetic data only, in throw-away workspaces made by this test: re-importing the same file, and the same
 * person written five ways, never doubles a customer, and a second workspace never sees or merges with the first's people.
 * No real workspace, file or customer is involved.
 */
class SyntheticHistoryImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function import(array $t, string $csv): void
    {
        $id = $this->actingAs($t['admin'])->post('/api/v1/imports', ['file' => UploadedFile::fake()->createWithContent('synthetic.csv', $csv)])->json('data.import.id');
        $this->actingAs($t['admin'])->postJson("/api/v1/imports/{$id}/process", ['mapping' => ['name' => 'full_name', 'mobile' => 'phone']])->assertOk();
    }

    private function people(array $t): int
    {
        return $this->asTenant($t['tenant'], fn () => Lead::query()->count());
    }

    public function test_the_same_file_twice_and_five_phone_spellings_make_one_person_each_and_workspaces_stay_apart(): void
    {
        $a = $this->provisionTenant('Synthetic Import A');
        $b = $this->provisionTenant('Synthetic Import B');

        $file = "name,mobile\nشخص تجريبي ١,0512345678\nشخص تجريبي ٢,512345679\nشخص تجريبي ٣,966512345680\nشخص تجريبي ٤,+966 51 234 5681\nشخص تجريبي ٥,٠٥١٢٣٤٥٦٨٢\n";
        $this->import($a, $file);
        $this->assertSame(5, $this->people($a));

        // The catch-up: the same history again adds nobody.
        $this->import($a, $file);
        $this->assertSame(5, $this->people($a), 're-importing the same file never doubles a customer');

        // One person, five spellings, in a second file: still one.
        $this->import($a, "name,mobile\nنفس الشخص,0512345678\nنفس الشخص,512345678\nنفس الشخص,966512345678\nنفس الشخص,+966 51 234 5678\nنفس الشخص,٠٥١٢٣٤٥٦٧٨\n");
        $this->assertSame(5, $this->people($a));

        // The other workspace holds none of it, and importing the same numbers there makes its own people, never a merge across.
        $this->assertSame(0, $this->people($b));
        $this->import($b, $file);
        $this->assertSame(5, $this->people($b));
        $this->assertSame(5, $this->people($a));
    }
}
