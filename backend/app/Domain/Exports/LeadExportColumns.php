<?php

namespace App\Domain\Exports;

use App\Domain\Leads\LeadTags;
use App\Enums\Role;
use App\Http\Middleware\HideRestrictedFields;
use App\Models\CustomField;
use App\Models\Lead;
use App\Models\User;

/** The columns a lead export carries, shared by the instant CSV and the background file so they never disagree. */
class LeadExportColumns
{
    /**
     * The workspace's own active fields this person may take with them, after the fixed columns. A marketing
     * manager reads none of what a person said about themselves, so none of these either (the same rule as
     * `HideRestrictedFields::PERSONAL`). The tenant scope keeps another workspace's fields out.
     *
     * @return list<CustomField>
     */
    public static function fieldsFor(User $user): array
    {
        if ($user->role === Role::MarketingManager) {
            return [];
        }

        return CustomField::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get()->all();
    }

    /**
     * @param  list<CustomField>  $fields
     * @return array<int,string>
     */
    public static function headings(array $fields = []): array
    {
        return [
            'Name', 'Phone', 'Email', 'City', 'Project', 'Platform', 'Campaign',
            'Status', 'Temperature', 'Score', 'Assigned To', 'Next Follow-up', 'Created At', 'Tags',
            ...array_map(fn (CustomField $f) => $f->label, $fields),
        ];
    }

    /**
     * @param  array<int,string>  $hidden  what the person's role keeps from them (Permissions::hiddenData): a role
     *                                     without contacts gets the rows with the phone and email left empty,
     *                                     the same as on screen.
     * @param  list<CustomField>  $fields  from fieldsFor(); the lead must have its `customFieldValues` loaded.
     * @return array<int,mixed>
     */
    public static function row(Lead $lead, array $hidden = [], array $fields = []): array
    {
        $contacts = ! in_array('contacts', $hidden, true);
        $values = $fields === [] ? collect() : $lead->customFieldValues->pluck('value', 'custom_field_id');

        return [
            // A lead that arrived without a name is often named by its number.
            $contacts ? $lead->full_name : HideRestrictedFields::redact($lead->full_name),
            $contacts ? ($lead->phone_normalized ?? $lead->phone) : null,
            $contacts ? $lead->email : null,
            $lead->city,
            $lead->project?->name,
            $lead->platform,
            $lead->campaign_name,
            $lead->status?->value,
            $lead->temperature?->value,
            (int) $lead->score,
            $lead->assignee?->name,
            $lead->next_follow_up_at?->toDateTimeString(),
            $lead->created_at?->toDateTimeString(),
            implode(', ', LeadTags::of($lead)),
            // An absent answer is an empty cell, never a zero.
            ...array_map(fn (CustomField $f) => $values->get($f->id), $fields),
        ];
    }
}
