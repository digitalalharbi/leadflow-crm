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

    /**
     * The adapters still build a correct, hashed request for every platform; whether the job may SEND it is the gate's
     * decision, and only a platform whose event is confirmed and which the owner switched on gets that far.
     *
     * @param  array<string,string>  $credentials
     */
    #[DataProvider('destinations')]
    public function test_the_request_for_each_platform_carries_only_hashed_identifiers(string $platform, array $credentials, string $url): void
    {
        $t = $this->provisionTenant('Dest '.$platform);
        Http::fake([$url => Http::response(['code' => 0, 'data' => []], 200)]);

        $export = $this->asTenant($t['tenant'], function () use ($platform) {
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+966500000071', 'email' => 'buyer71@example.test', 'status' => 'won', 'platform' => $platform]);

            return app(ConversionRecorder::class)->record($lead, ConversionEvent::Won);
        });

        $this->assertNotNull($export, "$platform records the conversion");

        $result = $this->asTenant($t['tenant'], fn () => app(ExporterRegistry::class)->get($platform)->send($export->load('lead'), $credentials));

        $this->assertTrue($result['ok']);
        Http::assertSent(function ($request) {
            $body = json_encode($request->data());

            return ! str_contains($body, '966500000071') && ! str_contains($body, '0500000071') && ! str_contains($body, 'buyer71@example.test');
        });
    }

    /** Unconfirmed event names are never sent, even to a workspace that connected the platform and a platform that is on. */
    public function test_an_unverified_platform_is_held_back_not_sent(): void
    {
        config(['integrations.outcome_feedback.snapchat' => true]);
        $t = $this->provisionTenant('Dest unverified');
        Http::fake();

        $export = $this->asTenant($t['tenant'], function () {
            Integration::create(['provider' => 'snapchat', 'name' => 'snapchat', 'status' => Integration::CONNECTED, 'is_active' => true, 'credentials' => ['access_token' => 'tok', 'pixel_id' => 'px1']]);
            $lead = Lead::create(['full_name' => 'عميل', 'phone_normalized' => '+966500000072', 'status' => 'won', 'platform' => 'snapchat']);

            return app(ConversionRecorder::class)->record($lead, ConversionEvent::Won);
        });

        $this->assertSame(ConversionExport::UNSUPPORTED, $export->status);
        (new SendConversionExport($export->id))->handle(app(ExporterRegistry::class), app(TenantContext::class));
        $this->assertSame(ConversionExport::UNSUPPORTED, $export->refresh()->status);
        Http::assertNothingSent();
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
