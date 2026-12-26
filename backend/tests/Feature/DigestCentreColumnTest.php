<?php

namespace Tests\Feature;

use App\Models\TenantSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The summaries centre keeps its setting per workspace: absent by default, an array once saved, never shared. */
class DigestCentreColumnTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_setting_is_empty_by_default_saved_as_an_array_and_stays_in_its_workspace(): void
    {
        $a = $this->provisionTenant('Digest A');
        $b = $this->provisionTenant('Digest B');

        $this->asTenant($a['tenant'], function () {
            $settings = TenantSetting::query()->firstOrFail();
            $this->assertNull($settings->digest_centre);
            $settings->update(['digest_centre' => ['send_hour' => 9]]);
        });

        $this->assertSame(['send_hour' => 9], $this->asTenant($a['tenant'], fn () => TenantSetting::query()->firstOrFail()->digest_centre));
        $this->assertNull($this->asTenant($b['tenant'], fn () => TenantSetting::query()->firstOrFail()->digest_centre));
    }
}
