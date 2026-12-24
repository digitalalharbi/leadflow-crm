<?php

namespace App\Domain\Tracking;

use App\Models\TrackingLink;
use App\Models\TrackingLinkRevision;

/**
 * The edit log. A link can be paused, or sent somewhere else, and every such change is written down with who made it.
 * Changing a link never touches an event already recorded: each event keeps the UTM, campaign and platform the link said
 * at that moment, so the past stays attributed the way it was.
 */
class LinkRevisions
{
    /** What an edit is called, from the fields it touched. */
    private const ACTIONS = [
        'destination_url' => 'destination_changed', 'wa_number' => 'destination_changed', 'wa_text' => 'destination_changed', 'destination_type' => 'destination_changed', 'landing_form_id' => 'destination_changed',
        'is_active' => 'toggled', 'link_source' => 'source_changed', 'name' => 'renamed',
    ];

    /** Fields whose change is a change to what later clicks are credited to. */
    public const ATTRIBUTION_FIELDS = ['channel', 'campaign_id', 'ad_id', 'creative_id', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'link_source'];

    /** @param  array<string,mixed>  $before  @param  array<string,mixed>  $after */
    public function record(TrackingLink $link, ?int $userId, array $before, array $after, ?string $reason = null, ?string $action = null): ?TrackingLinkRevision
    {
        $changed = array_keys(array_filter($after, fn ($v, $k) => ($before[$k] ?? null) != $v, ARRAY_FILTER_USE_BOTH));

        if ($changed === [] && $action === null) {
            return null;
        }

        $action ??= $this->actionFor($changed, $after);
        $link->forceFill(['revision' => $link->revision + 1])->saveQuietly();

        return TrackingLinkRevision::create([
            'tracking_link_id' => $link->id, 'user_id' => $userId, 'revision' => $link->revision, 'action' => $action, 'reason' => $reason,
            'changes' => [
                'before' => array_intersect_key($before, array_flip($changed)),
                'after' => array_intersect_key($after, array_flip($changed)),
                // Said in the log itself, so nobody reads an edit as a rewrite of the past.
                'applies_from' => now()->toIso8601String(),
                'affects_attribution' => array_values(array_intersect($changed, self::ATTRIBUTION_FIELDS)),
            ],
        ]);
    }

    /** @param  list<string>  $changed @param  array<string,mixed>  $after */
    private function actionFor(array $changed, array $after): string
    {
        foreach ($changed as $field) {
            $action = self::ACTIONS[$field] ?? null;

            if ($action === 'toggled') {
                return ($after['is_active'] ?? true) ? 'resumed' : 'paused';
            }

            if ($action !== null) {
                return $action;
            }
        }

        return 'updated';
    }
}
