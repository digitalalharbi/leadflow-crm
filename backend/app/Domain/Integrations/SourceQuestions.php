<?php

namespace App\Domain\Integrations;

use App\Models\Lead;
use App\Models\LeadSourceEvent;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * The questions a source's forms asked and how they were answered, from the registrations already kept.
 *
 * Every registration keeps what the platform sent (`lead_source_events.payload`). A form's answers arrive as fields of that
 * payload, keyed by the platform's own field name. This reads them as they are: the original key, how many registrations
 * answered it, and the commonest answers. It does not translate or merge two keys into one meaning; that is a mapping a
 * person confirms, not a guess made here. Identifiers, tracking tags and the envelope are not answers and are left out.
 */
class SourceQuestions
{
    /** Envelope and tracking fields that are not a customer's answer. */
    public const NOT_ANSWERS = [
        'id', 'lead_id', 'provider_lead_id', 'leadgen_id', 'form_id', 'ad_id', 'adset_id', 'ad_squad_id', 'campaign_id', 'account_id', 'ad_account_id',
        'created_time', 'created_at', 'timestamp', 'platform', 'source', 'campaign', 'campaign_name', 'adset_name', 'ad_squad_name', 'ad_name',
        'form_name', 'is_organic', 'fbclid', 'gclid', 'ttclid', 'scclid', 'li_fat_id', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term',
        'name', 'full_name', 'first_name', 'last_name', 'phone', 'phone_number', 'mobile', 'email',
    ];

    private const MAX_KEYS = 60;

    private const TOP_VALUES = 5;

    public function __construct(private readonly TenantContext $context) {}

    /** @return array<int,array<string,mixed>> one entry per form and field, most answered first */
    public function read(string $channel, int $days = 30): array
    {
        $tenant = $this->context->get();

        if ($tenant === null) {
            return [];
        }

        $rows = DB::select(
            'select coalesce(e.form_name, \'\') as form, k.key as field, k.value as answer, count(*) as n
               from lead_source_events e
               cross join lateral jsonb_each_text(case when jsonb_typeof(e.payload) = \'object\' then e.payload else \'{}\'::jsonb end) as k(key, value)
              where e.tenant_id = ? and e.provider = ? and e.received_at >= ? and e.payload is not null
                and k.value <> \'\' and k.key <> all(?::text[])
              group by 1, 2, 3
              limit 20000',
            [$tenant->id, $channel, now()->subDays(max(1, min(365, $days))), '{'.implode(',', array_map(fn ($k) => '"'.$k.'"', self::NOT_ANSWERS)).'}'],
        );

        $fields = [];

        foreach ($rows as $row) {
            $key = $row->form."\0".$row->field;
            $fields[$key] ??= ['form' => $row->form === '' ? null : $row->form, 'field' => $row->field, 'answered' => 0, 'values' => []];
            $fields[$key]['answered'] += (int) $row->n;
            $fields[$key]['values'][] = ['value' => mb_substr((string) $row->answer, 0, 80), 'count' => (int) $row->n];
        }

        $out = array_map(function (array $f) {
            usort($f['values'], fn ($a, $b) => $b['count'] <=> $a['count']);
            $f['distinct'] = count($f['values']);
            $f['values'] = array_slice($f['values'], 0, self::TOP_VALUES);

            return $f;
        }, array_values($fields));

        usort($out, fn ($a, $b) => $b['answered'] <=> $a['answered']);

        return array_slice($out, 0, self::MAX_KEYS);
    }

    /**
     * Every registration of one lead, newest first, with the answers each one carried as the platform named them.
     * A returning person keeps each registration's own answers: the later ones are never merged over the first.
     *
     * @return array<int,array<string,mixed>>
     */
    public function forLead(Lead $lead): array
    {
        return LeadSourceEvent::query()
            ->where('lead_id', $lead->id)
            ->orderByDesc('received_at')
            ->limit(50)
            ->get()
            ->map(function (LeadSourceEvent $e) {
                $payload = is_array($e->payload) ? $e->payload : [];
                $answers = [];

                foreach ($payload as $key => $value) {
                    if (in_array($key, self::NOT_ANSWERS, true) || ! is_scalar($value) || (string) $value === '') {
                        continue;
                    }

                    $answers[] = ['field' => (string) $key, 'value' => mb_substr((string) $value, 0, 500)];
                }

                return [
                    'provider' => $e->provider,
                    'form' => $e->form_name,
                    'campaign' => $e->campaign_name,
                    'adset' => $e->adset_name,
                    'ad' => $e->ad_name,
                    'received_at' => $e->received_at?->toIso8601String(),
                    'was_duplicate' => (bool) $e->was_duplicate,
                    // As the person wrote them on this form, kept per registration: the lead keeps one name, the history keeps every spelling.
                    'written_as' => array_filter([
                        'name' => $this->firstOf($payload, ['full_name', 'name']) ?? trim(($this->firstOf($payload, ['first_name']) ?? '').' '.($this->firstOf($payload, ['last_name']) ?? '')) ?: null,
                        'phone' => $this->firstOf($payload, ['phone', 'phone_number', 'mobile']),
                    ]),
                    'answers' => array_slice($answers, 0, 60),
                ];
            })
            ->all();
    }

    /** The first of these keys that holds plain text, shortened. */
    private function firstOf(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($payload[$key]) && is_scalar($payload[$key]) && trim((string) $payload[$key]) !== '') {
                return mb_substr(trim((string) $payload[$key]), 0, 120);
            }
        }

        return null;
    }
}
