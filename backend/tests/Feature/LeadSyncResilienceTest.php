<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Notifications\ImportantNotification;
use App\Services\Integrations\LeadPuller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** A burst bigger than a page is read whole, a first read stays one page, and an ending connection is announced. */
class LeadSyncResilienceTest extends TestCase
{
    use RefreshDatabase;

    private array $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->provisionTenant('Sync Co');
    }

    private function meta(array $with = []): Integration
    {
        return $this->asTenant($this->t['tenant'], fn () => Integration::create($with + [
            'provider' => 'meta', 'name' => 'Meta', 'status' => Integration::CONNECTED, 'is_active' => true,
            'credentials' => ['access_token' => 'tok'], 'config' => ['form_id' => '777'],
        ]));
    }

    private function row(string $id, string $phone): array
    {
        return ['id' => $id, 'field_data' => [['name' => 'full_name', 'values' => ['عميل '.$id]], ['name' => 'phone_number', 'values' => [$phone]]]];
    }

    private function pull(Integration $integration): array
    {
        return $this->asTenant($this->t['tenant'], fn () => app(LeadPuller::class)->pull($this->t['tenant'], $integration));
    }

    private function pages(string $next): void
    {
        Http::fakeSequence()
            ->push(['data' => [$this->row('1', '+966500000011')], 'paging' => ['next' => $next]])
            ->push(['data' => [$this->row('2', '+966500000012')]]);
    }

    public function test_a_later_read_follows_the_next_page(): void
    {
        $this->pages('https://graph.facebook.com/v21.0/777/leads?after=x');

        $result = $this->pull($this->meta(['last_synced_at' => now()->subHour()]));

        $this->assertSame(2, $result['created']);
        Http::assertSentCount(2);
    }

    public function test_a_first_read_takes_one_page_and_a_foreign_next_address_is_never_followed(): void
    {
        $this->pages('https://graph.facebook.com/v21.0/777/leads?after=x');
        $this->assertSame(1, $this->pull($this->meta())['created']);
        Http::assertSentCount(1);

        Http::swap(new Factory);
        $this->pages('https://evil.example/leads');
        $this->pull($this->meta(['last_synced_at' => now()->subHour(), 'name' => 'Meta 2']));
        Http::assertSentCount(1);
    }

    public function test_the_admins_are_told_before_a_connection_ends(): void
    {
        Notification::fake();
        $this->meta(['credentials' => ['access_token' => 'tok', 'expires_at' => now()->addDays(3)->toIso8601String()]]);
        $this->meta(['name' => 'بعيد', 'credentials' => ['access_token' => 'tok', 'expires_at' => now()->addDays(40)->toIso8601String()]]);

        $this->artisan('leadflow:watch-connections')->expectsOutputToContain('1 ending soon')->assertSuccessful();
        Notification::assertSentTo($this->t['admin'], ImportantNotification::class);
    }
}
