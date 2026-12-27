<?php

namespace Tests\Feature;

use App\DataTransferObjects\IncomingLead;
use App\Domain\Leads\LeadCountry;
use App\Enums\IntegrationProvider;
use App\Events\LeadCreated;
use App\Events\LeadSignal;
use App\Models\Lead;
use App\Services\Leads\LeadIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Where a customer is: a country somebody stated is kept as stated, the phone's prefix is only a hint when nothing was said, and the
 * backfill never touches a lead that has an answer and never crosses a workspace.
 *
 * Tenant isolation: test_the_backfill_stays_inside_each_workspace.
 */
class LeadGeographyCaptureTest extends TestCase
{
    use RefreshDatabase;

    private function ingest(array $t, array $data): Lead
    {
        // The created-lead event is not what is under test here; faking only it keeps model events running.
        Event::fake([LeadCreated::class, LeadSignal::class]);
        $result = app(LeadIngestionService::class)->ingest($t['tenant'], IncomingLead::fromArray(IntegrationProvider::GenericWebhook, $data));

        return $this->asTenant($t['tenant'], fn () => Lead::findOrFail($result->lead->id));
    }

    public function test_names_codes_and_prefixes_read_as_countries(): void
    {
        $this->assertSame('AE', LeadCountry::normalize('الإمارات'));
        $this->assertSame('KW', LeadCountry::normalize(' kw '));
        $this->assertNull(LeadCountry::normalize('Atlantis'));
        $this->assertSame('SA', LeadCountry::fromPhone('+966551234567'));
        $this->assertSame('AE', LeadCountry::fromPhone('+971501234567'));
        $this->assertNull(LeadCountry::fromPhone('0551234567'));
        $this->assertSame('city', LeadCountry::precision('SA', null, 'الرياض'));
        $this->assertSame('region', LeadCountry::precision('SA', 'نجد', null));
        $this->assertSame('country', LeadCountry::precision('SA', null, null));
        $this->assertNull(LeadCountry::precision(null, 'x', 'y'));
    }

    public function test_a_stated_country_wins_over_the_phone_and_says_who_stated_it(): void
    {
        $t = $this->provisionTenant('Geo Co');
        $lead = $this->ingest($t, ['full_name' => 'عميل', 'phone' => '0551230001', 'country' => 'الكويت', 'city' => 'الكويت', 'geo_source' => 'stated_form']);

        $this->assertSame('KW', $lead->country);
        $this->assertSame('stated_form', $lead->geo_source);
        $this->assertSame('city', $lead->geo_precision);
    }

    public function test_the_lead_profile_carries_the_country_with_its_source_and_precision_and_null_when_absent(): void
    {
        $a = $this->provisionTenant('Geo Profile A');
        $b = $this->provisionTenant('Geo Profile B');
        $said = $this->ingest($a, ['full_name' => 'عميل', 'phone' => '0551230011', 'country' => 'الكويت', 'city' => 'الكويت', 'geo_source' => 'stated_form']);
        $none = $this->asTenant($a['tenant'], fn () => Lead::create(['full_name' => 'بلا بلد', 'phone_normalized' => '+9665512300'.self::uniqueDigits(2), 'status' => 'new', 'platform' => 'meta']));

        $lead = $this->actingAs($a['admin'])->getJson("/api/v1/leads/{$said->uuid}")->assertOk()->json('data.lead');
        $this->assertSame(['KW', 'stated_form', 'city'], [$lead['country'], $lead['geo_source'], $lead['geo_precision']]);

        $empty = $this->actingAs($a['admin'])->getJson("/api/v1/leads/{$none->uuid}")->assertOk()->json('data.lead');
        $this->assertNull($empty['country']);
        $this->assertNull($empty['geo_source']);

        $this->actingAs($b['admin'])->getJson("/api/v1/leads/{$said->uuid}")->assertNotFound();
    }

    public function test_with_nothing_said_the_phone_prefix_is_a_marked_hint(): void
    {
        $t = $this->provisionTenant('Geo Co');
        $lead = $this->ingest($t, ['full_name' => 'عميل', 'phone' => '+971501230002']);

        $this->assertSame('AE', $lead->country);
        $this->assertSame('phone_prefix_inferred', $lead->geo_source);
        $this->assertSame('country', $lead->geo_precision);
    }

    public function test_a_returning_customer_who_now_states_a_country_replaces_the_hint_but_never_a_statement(): void
    {
        $t = $this->provisionTenant('Geo Co');
        $this->ingest($t, ['full_name' => 'عميل', 'phone' => '0551230003']);
        $lead = $this->ingest($t, ['full_name' => 'عميل', 'phone' => '0551230003', 'country' => 'AE', 'geo_source' => 'stated_customer']);

        $this->assertSame('AE', $lead->country);
        $this->assertSame('stated_customer', $lead->geo_source);

        $lead = $this->ingest($t, ['full_name' => 'عميل', 'phone' => '0551230003', 'country' => 'QA']);
        $this->assertSame('AE', $lead->country, 'a statement is not replaced');
    }

    public function test_the_backfill_fills_only_empty_leads_in_batches_and_stays_inside_each_workspace(): void
    {
        $a = $this->provisionTenant('Geo A');
        $b = $this->provisionTenant('Geo B');

        foreach ([$a, $b] as $t) {
            $this->asTenant($t['tenant'], function () {
                foreach (['+971500000001', '+971500000002', '+966500000003'] as $i => $phone) {
                    Lead::create(['full_name' => "عميل {$i}", 'phone' => $phone, 'phone_normalized' => $phone, 'status' => 'new']);
                }

                $kept = Lead::create(['full_name' => 'ثابت', 'phone' => '+971500000009', 'phone_normalized' => '+971500000009', 'status' => 'new']);
                $kept->forceFill(['country' => 'QA', 'geo_source' => 'stated_customer', 'geo_precision' => 'country'])->save();
            });
        }

        Artisan::call('leadflow:backfill-geography', ['--tenant' => $a['tenant']->slug]);
        $this->assertSame(0, $this->asTenant($a['tenant'], fn () => Lead::whereNotNull('country')->where('geo_source', 'phone_prefix_inferred')->count()), 'a dry run writes nothing');

        Artisan::call('leadflow:backfill-geography', ['--tenant' => $a['tenant']->slug, '--apply' => true, '--batch' => 2]);

        $this->asTenant($a['tenant'], function () {
            $this->assertSame(3, Lead::where('geo_source', 'phone_prefix_inferred')->count());
            $this->assertSame('QA', Lead::where('full_name', 'ثابت')->value('country'), 'a recorded country is never touched');
        });
        $this->asTenant($b['tenant'], fn () => $this->assertSame(0, Lead::where('geo_source', 'phone_prefix_inferred')->count()));

        Artisan::call('leadflow:backfill-geography', ['--tenant' => $a['tenant']->slug, '--apply' => true]);
        $this->asTenant($a['tenant'], fn () => $this->assertSame(3, Lead::where('geo_source', 'phone_prefix_inferred')->count(), 'a second run changes nothing'));
    }

    public function test_undo_takes_back_only_what_the_backfill_guessed_and_stays_inside_each_workspace(): void
    {
        $a = $this->provisionTenant('Geo Undo A');
        $b = $this->provisionTenant('Geo Undo B');

        foreach ([$a, $b] as $t) {
            $this->asTenant($t['tenant'], function () {
                foreach (['+971500000011', '+971500000012'] as $i => $phone) {
                    Lead::create(['full_name' => "عميل {$i}", 'phone' => $phone, 'phone_normalized' => $phone, 'status' => 'new']);
                }
            });
        }

        foreach ([$a, $b] as $t) {
            Artisan::call('leadflow:backfill-geography', ['--tenant' => $t['tenant']->slug, '--apply' => true]);
        }

        // One of workspace A's guesses is later replaced by what the customer said.
        $this->asTenant($a['tenant'], fn () => Lead::where('phone_normalized', '+971500000012')->first()->forceFill(['country' => 'QA', 'geo_source' => 'stated_customer'])->save());

        Artisan::call('leadflow:backfill-geography', ['--tenant' => $a['tenant']->slug, '--undo' => true]);
        $this->asTenant($a['tenant'], fn () => $this->assertSame(1, Lead::where('geo_source', 'phone_prefix_inferred')->count(), 'a dry-run undo writes nothing'));

        Artisan::call('leadflow:backfill-geography', ['--tenant' => $a['tenant']->slug, '--undo' => true, '--apply' => true]);

        $this->asTenant($a['tenant'], function () {
            $this->assertNull(Lead::where('phone_normalized', '+971500000011')->first()->country, 'the guess is gone, absent not a default');
            $this->assertSame('QA', Lead::where('phone_normalized', '+971500000012')->value('country'), 'a statement is never taken back');
            $this->assertSame(0, Lead::whereNotNull('geo_backfilled_at')->count());
        });
        $this->asTenant($b['tenant'], fn () => $this->assertSame(2, Lead::whereNotNull('country')->count(), "the other workspace's backfill is untouched"));

        Artisan::call('leadflow:backfill-geography', ['--tenant' => $a['tenant']->slug, '--apply' => true]);
        $this->asTenant($a['tenant'], fn () => $this->assertSame('AE', Lead::where('phone_normalized', '+971500000011')->value('country'), 'it can be run again after an undo'));
    }
}
