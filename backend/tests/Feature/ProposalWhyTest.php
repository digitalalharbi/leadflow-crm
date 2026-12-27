<?php

namespace Tests\Feature;

use App\Domain\Actions\ActionGateway;
use App\Domain\Actions\ProposalPresenter;
use App\Domain\Actions\ProposalWhy;
use App\Enums\LeadStatus;
use App\Models\Campaign;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProposalWhyTest extends TestCase
{
    use RefreshDatabase;

    private function campaignWith(array $tenant, int $leads, int $qualified): Campaign
    {
        return $this->asTenant($tenant['tenant'], function () use ($leads, $qualified) {
            $c = Campaign::create(['platform' => 'meta', 'external_id' => 'w'.self::uniqueDigits(5), 'name' => 'حملة', 'origin' => 'sync', 'status' => 'active', 'daily_budget_minor' => 10000]);
            for ($i = 0; $i < $leads; $i++) {
                Lead::create(['full_name' => 'ع', 'phone_normalized' => '+9665'.self::uniqueDigits(8), 'status' => $i < $qualified ? LeadStatus::Qualified : LeadStatus::New, 'campaign_ref_id' => $c->id]);
            }

            return $c;
        });
    }

    private function proposalFor(array $tenant, Campaign $c)
    {
        return $this->asTenant($tenant['tenant'], fn () => app(ActionGateway::class)->propose([
            'action' => 'pause', 'platform' => 'meta', 'campaign_id' => $c->id, 'payload' => [], 'reason' => 'لا مؤهلين',
        ], $tenant['admin'], 'campaign'));
    }

    public function test_the_why_is_reason_evidence_and_confidence_from_whole_counts(): void
    {
        $a = $this->provisionTenant('Why A');
        $proposal = $this->proposalFor($a, $this->campaignWith($a, 20, 4));

        $why = $this->asTenant($a['tenant'], fn () => ProposalPresenter::present($proposal)['why']);

        $this->assertSame('لا مؤهلين', $why['reason']);
        $this->assertSame(['action' => 'pause', 'leads' => 20, 'qualified' => 4], $why['evidence']);
        $this->assertSame('medium', $why['confidence']);
        $this->assertFalse($why['uses_ai']);
        $this->assertStringContainsString('/leads?campaign_ref=', (string) $why['link']);
        $this->assertStringNotContainsString('daily_budget', json_encode($why));
        $this->assertStringNotContainsString('spend', json_encode($why));
    }

    public function test_confidence_follows_the_sample(): void
    {
        $this->assertSame('low', ProposalWhy::confidence(0));
        $this->assertSame('low', ProposalWhy::confidence(14));
        $this->assertSame('medium', ProposalWhy::confidence(15));
        $this->assertSame('high', ProposalWhy::confidence(50));
    }

    public function test_another_workspaces_leads_are_never_counted(): void
    {
        $a = $this->provisionTenant('Why A');
        $b = $this->provisionTenant('Why B');
        $mine = $this->campaignWith($a, 2, 0);
        $this->campaignWith($b, 30, 30);
        $proposal = $this->proposalFor($a, $mine);

        $why = $this->asTenant($a['tenant'], fn () => ProposalWhy::for($proposal));

        $this->assertSame(2, $why['evidence']['leads']);
        $this->assertSame(0, $why['evidence']['qualified']);
        $this->assertSame('low', $why['confidence']);
    }
}
