<?php

namespace App\Domain\Contacts;

use App\Models\Contact;
use App\Models\Lead;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Finds or makes the person behind a lead, by the same normalised phone the duplicate rule uses. No phone, then the email
 * (lower-cased). No fuzzy matching on names, ever. The person's name is only a label from the first arrival.
 */
class ContactResolver
{
    /** The contact for a lead, created if this is the first time this number or email is seen in the workspace. */
    public function attach(Lead $lead): ?Contact
    {
        if ($lead->contact_id !== null) {
            return Contact::query()->find($lead->contact_id);
        }

        $phone = filled($lead->phone_normalized) ? $lead->phone_normalized : null;
        $email = filled($lead->email) ? mb_strtolower(trim((string) $lead->email)) : null;

        if ($phone === null && $email === null) {
            return null;
        }

        $contact = $this->find($phone, $email) ?? $this->create($lead, $phone, $email);

        $lead->forceFill(['contact_id' => $contact->id])->saveQuietly();

        return $contact;
    }

    public function find(?string $phone, ?string $email): ?Contact
    {
        if ($phone !== null) {
            return Contact::query()->where('phone_normalized', $phone)->first();
        }

        // An email names a person only when there is no phone at all: a shared family or company address must not join people.
        return $email !== null ? Contact::query()->whereNull('phone_normalized')->where('email_normalized', $email)->first() : null;
    }

    private function create(Lead $lead, ?string $phone, ?string $email): Contact
    {
        try {
            // A savepoint: a lost race on the unique number must not abort the lead's own transaction.
            return DB::transaction(fn () => Contact::create([
                'phone_normalized' => $phone, 'email_normalized' => $email,
                'display_name' => $lead->full_name ? mb_substr((string) $lead->full_name, 0, 255) : null,
                'first_seen_at' => $lead->created_at ?? now(),
            ]));
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505' && ($found = $this->find($phone, $email))) {
                return $found;
            }

            throw $e;
        }
    }
}
