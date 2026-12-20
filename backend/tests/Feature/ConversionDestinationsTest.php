<?php

namespace Tests\Feature;

use App\Domain\Conversions\ConversionEvent;
use App\Domain\Conversions\ConversionRecorder;
use App\Domain\Conversions\ExporterRegistry;
use App\Jobs\SendConversionExport;
use App\Models\ConversionExport;
use App\Models\Integration;
use App\Models\Lead;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Every platform with a conversion adapter receives a won lead with hashed identifiers, and only its own workspace's keys are used. */
class ConversionDestinationsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0:string,1:array<string,string>,2:string}> */
    public static function destinations(): array
    {
        return [
            'snapchat' => ['snapchat', ['access_token' => 'tok', 'pixel_id' => 'px1'], 'tr.snapchat.com/*'],
            'tiktok' => ['tiktok', ['access_token' => 'tok', 'event_set_id' => 'es1'], 'business-api.tiktok.com/*'],
            'linkedin' => ['linkedin', ['access_token' => 'tok', 'conversion_won' => '12345'], 'api.linkedin.com/*'],
        ];
    }

    /** @param array<string,string> $credentials */
    #[DataProvider('destinations')]
    public function test_a_won_lead_reaches_the_platform_with_hashed_phone(string $platform, array $credentials, string $url): void
    {
        $t = $this->provisionTenant('Dest '.$platform);
        Http::fake([$url => Http::response(['code' => 0, 'data' => []], 200)]);

        $export = $this->asTenant($t['tenant'], function () use ($platform, $credentials) {
            Integration::create(['provider' => $platform, 'name' => $platform, 'status' => Integration::CONNECTED, 'is_active' => true, 'credentials' => $credentials]);
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+966500000071', 'email' => 'buyer71@example.test', 'status' => 'won', 'platform' => $platform]);

            return app(ConversionRecorder::class)->record($lead, ConversionEvent::Won);
        });

        $this->assertNotNull($export, "$platform records the conversion");
        (new SendConversionExport($export->id))->handle(app(ExporterRegistry::class), app(TenantContext::class));

        $this->assertSame(ConversionExport::SENT, $export->refresh()->status);
        Http::assertSent(function ($request) {
            $body = json_encode($request->data());

            return ! str_contains($body, '966500000071') && ! str_contains($body, '0500000071') && ! str_contains($body, 'buyer71@example.test');
        });
    }

    public function test_another_workspaces_keys_are_never_used(): void
    {
        $a = $this->provisionTenant('Alpha');
        $b = $this->provisionTenant('Beta');
        Http::fake(['tr.snapchat.com/*' => Http::response([], 200)]);

        $this->asTenant($b['tenant'], fn () => Integration::create([
            'provider' => 'snapchat', 'name' => 'Snap', 'status' => Integration::CONNECTED, 'is_active' => true, 'credentials' => ['access_token' => 'beta-token', 'pixel_id' => 'beta-px'],
        ]));

        $export = $this->asTenant($a['tenant'], fn () => app(ConversionRecorder::class)->record(
            Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+966500000072', 'status' => 'won', 'platform' => 'snapchat']),
            ConversionEvent::Won,
        ));
        (new SendConversionExport($export->id))->handle(app(ExporterRegistry::class), app(TenantContext::class));

        Http::assertNothingSent();
        $this->assertNotSame(ConversionExport::SENT, $export->refresh()->status);
    }
}
