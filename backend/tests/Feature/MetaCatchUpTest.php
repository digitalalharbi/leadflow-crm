<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\IntegrationCatchup;
use App\Models\Lead;
use App\Services\Integrations\SourceCatchUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The history of a Meta form is brought in by its date, once, and only into the workspace that asked. */
class MetaCatchUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_meta_catchup_asks_meta_for_the_window_takes_each_lead_once_and_stays_in_its_workspace(): void
    {
        Event::fake(array_map(fn ($f) => 'App\\Events\\'.basename($f, '.php'), glob(app_path('Events/Lead*.php'))));
        $a = $this->provisionTenant('Meta Catch A');
        $b = $this->provisionTenant('Meta Catch B');
        $make = fn (array $t) => $this->asTenant($t['tenant'], fn () => Integration::create([
            'provider' => 'meta', 'name' => 'Meta', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'tok'], 'config' => ['form_id' => '777'],
        ]));
        $ia = $make($a);
        $make($b);
        $row = fn (string $id, string $phone) => ['id' => $id, 'created_time' => now()->subDays(5)->toIso8601String(), 'field_data' => [['name' => 'full_name', 'values' => ['عميل '.$id]], ['name' => 'phone_number', 'values' => [$phone]]]];
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => [$row('m1', '0500000021'), $row('m2', '+966 50 000 0022')]])]);
        $catchup = fn () => $this->asTenant($a['tenant'], fn () => IntegrationCatchup::create(['integration_id' => $ia->id, 'since_at' => now()->subDays(30)->startOfDay(), 'status' => IntegrationCatchup::QUEUED]));

        $first = app(SourceCatchUp::class)->run($catchup());
        $second = app(SourceCatchUp::class)->run($catchup());

        $this->assertSame(IntegrationCatchup::DONE, $first->status);
        $this->assertSame(2, $first->created);
        $this->assertSame(0, $second->created);
        $this->assertSame(2, Lead::withoutGlobalScopes()->where('tenant_id', $a['tenant']->id)->count());
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $b['tenant']->id)->count());
        Http::assertSent(fn ($r) => str_contains($r->url(), '/777/leads') && str_contains(urldecode($r->url()), 'time_created') && $r->hasHeader('Authorization', 'Bearer tok'));
    }
}
