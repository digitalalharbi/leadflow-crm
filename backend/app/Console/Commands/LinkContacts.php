<?php

namespace App\Console\Commands;

use App\Domain\Contacts\ContactResolver;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/**
 * Gives existing leads their contact. Preview unless --apply is given.
 *
 * Only links: no lead is merged, split, moved to another project or re-classified. Before the contact table the same number
 * could be on one lead only, so each number becomes one contact with one opportunity. Leads with no phone and no email stay
 * unlinked and are counted as such.
 */
class LinkContacts extends Command
{
    protected $signature = 'leadflow:contacts-link
        {--tenant= : only this tenant slug}
        {--limit=50000 : most leads per tenant}
        {--apply : write the links; without it nothing is written}';

    protected $description = 'Link existing leads to their contact (preview by default)';

    public function handle(TenantContext $context, ContactResolver $contacts): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'APPLY: links are written.' : 'PREVIEW: nothing is written. Add --apply to write.');

        $tenants = $context->withoutScope(fn () => Tenant::where('is_active', true)->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->get());

        foreach ($tenants as $tenant) {
            $context->withTenant($tenant, function () use ($tenant, $contacts, $apply) {
                $linked = 0;
                $new = [];
                $unreachable = 0;

                Lead::withTrashed()->reorder()->whereNull('contact_id')->orderBy('id')->limit(max(1, (int) $this->option('limit')))->get()
                    ->each(function (Lead $lead) use ($contacts, $apply, &$linked, &$new, &$unreachable) {
                        $phone = filled($lead->phone_normalized) ? $lead->phone_normalized : null;
                        $email = filled($lead->email) ? mb_strtolower(trim((string) $lead->email)) : null;

                        if ($phone === null && $email === null) {
                            $unreachable++;

                            return;
                        }

                        $key = $phone ?? "e:{$email}";
                        $new[$key] = true;
                        $linked++;

                        $apply && $contacts->attach($lead);
                    });

                $this->line(sprintf('%s: %d leads %s, %d have no phone or email (stay unlinked), contacts in workspace now %d',
                    $tenant->slug, $linked, $apply ? 'linked' : 'would be linked', $unreachable, Contact::query()->count()));
            });
        }

        return self::SUCCESS;
    }
}
