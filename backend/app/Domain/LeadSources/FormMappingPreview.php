<?php

namespace App\Domain\LeadSources;

use App\Models\Lead;
use App\Models\Project;
use App\Services\Leads\PhoneNormalizer;
use App\Support\TenantContext;

/**
 * A dry run of a form's mapping: what one set of answers would become, before anything is saved and without writing a row.
 *
 * The answers come from one of two places and the result says which:
 *   provided  a sample the person typed or pasted (values are returned, they are theirs)
 *   stored    the question names of leads that already arrived through this form (names only: another person's answers are never echoed)
 *   none      nothing to read yet
 */
class FormMappingPreview
{
    /** Question wording → where it usually belongs; a suggestion for the person, never applied without them. */
    private const GUESS = [
        'full_name' => ['full_name', 'name', 'fullname', 'الاسم', 'الاسم الكامل', 'اسمك', 'first_name_last_name'],
        'first_name' => ['first_name', 'firstname', 'الاسم الأول'],
        'last_name' => ['last_name', 'lastname', 'اسم العائلة'],
        'phone' => ['phone', 'phone_number', 'mobile', 'mobile_number', 'whatsapp', 'tel', 'الجوال', 'رقم الجوال', 'رقم الهاتف', 'الهاتف', 'رقم_الجوال'],
        'email' => ['email', 'email_address', 'mail', 'البريد', 'البريد الإلكتروني'],
        'city' => ['city', 'city_name', 'المدينة'],
        'budget_max' => ['budget', 'الميزانية'],
        'preferred_location' => ['location', 'district', 'الحي', 'الموقع'],
        'preferred_property_type' => ['property_type', 'نوع العقار'],
        'purchase_timeline' => ['timeline', 'متى تخطط للشراء'],
    ];

    private const CONSENT = '/consent|agree|privacy|terms|opt[\s_-]?in|موافق|أوافق|اوافق|الخصوصية|الشروط/iu';

    public function __construct(private PhoneNormalizer $phones, private TenantContext $context) {}

    /**
     * @param  array<string,string>  $fieldMapping  question => target (the same shape the mapping is saved in)
     * @param  array<string,mixed>|null  $sample  question => answer, typed by the person
     * @return array<string,mixed>
     */
    public function run(Project $project, string $provider, string $formRef, array $fieldMapping, ?array $sample): array
    {
        $from = 'none';
        $answers = [];

        if ($sample !== null && $sample !== []) {
            $from = 'provided';

            foreach (array_slice($sample, 0, 40, true) as $k => $v) {
                if (is_scalar($v)) {
                    $answers[mb_strtolower((string) $k)] = mb_substr(trim((string) $v), 0, 300);
                }
            }
        } else {
            $stored = $this->storedKeys($provider, $formRef);

            if ($stored !== []) {
                $from = 'stored';
                $answers = array_fill_keys($stored, null);
            }
        }

        $targets = [];
        $mapped = [];
        $unmapped = [];
        $lowered = [];

        foreach ($fieldMapping as $q => $t) {
            $lowered[mb_strtolower((string) $q)] = (string) $t;
        }

        foreach ($answers as $question => $value) {
            $target = $lowered[$question] ?? null;

            if ($target === null) {
                $unmapped[] = $question;

                continue;
            }

            $filled = $from === 'stored' ? null : ($value !== null && $value !== '');
            $row = ['question' => $question, 'target' => $target, 'filled' => $filled];

            if ($from === 'provided') {
                $row['value'] = $value;
            }

            $mapped[] = $row;
            $targets[$target] = $filled === true || ($from === 'stored');
        }

        $hasPhone = ! empty($targets['phone']);
        $hasEmail = ! empty($targets['email']);
        $identity = ['phone' => $hasPhone, 'email' => $hasEmail];
        $out = [
            'sample_from' => $from,
            'project' => ['id' => $project->uuid, 'name' => $project->name],
            'mapped' => $mapped,
            'unmapped_questions' => array_values($unmapped),
            'suggested_mapping' => $this->suggest($unmapped),
            'identity' => $identity,
            // A lead needs a phone or an email to exist at all; the mapping that names neither would lose every lead.
            'accepted' => $from === 'none' ? null : ($hasPhone || $hasEmail),
            'consent' => $this->consent(array_keys($answers), $lowered),
            'phone_normalised' => null,
            'matches_existing' => null,
        ];

        if ($from === 'provided') {
            $phone = null;

            foreach ($mapped as $row) {
                if ($row['target'] === 'phone' && ($row['value'] ?? '') !== '') {
                    $phone = (string) $row['value'];
                }
            }

            $country = $this->context->get()?->settings?->default_country_code ?? '966';
            $normal = $phone !== null ? $this->phones->normalize($phone, (string) $country) : null;
            $out['phone_normalised'] = $normal;
            $out['accepted'] = ($phone !== null && $normal === null) ? false : ($normal !== null || $hasEmail);
            $out['reason'] = $phone !== null && $normal === null ? 'phone_invalid' : (! $out['accepted'] ? 'no_identity' : null);
            // Only whether the number is already known: never whose it is.
            $out['matches_existing'] = $normal !== null ? Lead::query()->where('phone_normalized', $normal)->exists() : null;
        }

        return $out;
    }

    /** @return list<string> question names that real leads of this form carried, newest few, never their values */
    private function storedKeys(string $provider, string $formRef): array
    {
        $keys = [];

        foreach (Lead::query()->reorder()->where('provider', $provider)->where('form_id', $formRef)->latest('id')->limit(5)->get(['id', 'provider_payload']) as $lead) {
            foreach (LeadFormMappings::answers((array) $lead->provider_payload) as $k => $v) {
                if (is_scalar($v) && ! in_array($k, ['campaign_id', 'form_id', 'lead_id', 'created_time', 'leadgen_id'], true) && mb_strlen($k) <= 80) {
                    $keys[$k] = true;
                }
            }
        }

        return array_slice(array_keys($keys), 0, 40);
    }

    /** @param  list<string>  $questions @return array<string,string> */
    private function suggest(array $questions): array
    {
        $out = [];

        foreach ($questions as $q) {
            $q = (string) $q;
            $folded = trim(preg_replace('/[\s\-]+/u', '_', mb_strtolower($q)) ?? $q, '_');

            foreach (self::GUESS as $target => $names) {
                if (in_array($folded, array_map(fn ($n) => trim(preg_replace('/[\s\-]+/u', '_', mb_strtolower($n)) ?? $n, '_'), $names), true) && ! in_array($target, $out, true)) {
                    $out[$q] = $target;

                    break;
                }
            }
        }

        return $out;
    }

    /** @param  list<string>  $questions @param  array<string,string>  $map @return array{question: ?string, mapped: bool} */
    private function consent(array $questions, array $map): array
    {
        foreach ($questions as $q) {
            if (preg_match(self::CONSENT, (string) $q) === 1) {
                return ['question' => (string) $q, 'mapped' => isset($map[$q])];
            }
        }

        return ['question' => null, 'mapped' => false];
    }
}
