<?php

namespace App\Domain\Access;

use Illuminate\Http\Request;

/**
 * Which permission a request needs, worked out from what it is: the area (the first part of the
 * path) and what it does to it (the verb, or a word at the end of the path).
 *
 * Reading the route rather than annotating every one keeps the table in a single place and means
 * a new route in a known area is governed the day it is added. A route in no known area returns
 * null, and for the specialised roles null means refused.
 */
class RoutePermission
{
    /** Paths every signed-in person may use, whatever their role. */
    private const OPEN = ['auth', 'notifications', 'branding', 'whatsapp/capability', 'email/capability', 'email/mailboxes', 'roles', 'billing', 'super-admin',
        // Background exports check who may export what themselves: the leads list needs the export right, the
        // company archive an admin — and each person sees only their own files.
        'exports'];

    /** First path segment → area. */
    private const AREAS = [
        'dashboard' => 'dashboard', 'audit' => 'audit', 'insights' => 'analytics', 'analytics' => 'analytics', 'kpis' => 'analytics', 'anomalies' => 'analytics', 'recommended-actions' => 'analytics', 'anomaly-settings' => 'automation',
        'leads' => 'leads', 'tasks' => 'leads', 'work' => 'leads', 'my-day' => 'leads', 'pipeline' => 'leads', 'sales' => 'leads', 'follow-ups' => 'leads', 'qualification' => 'leads',
        'imports' => 'leads', 'search' => 'leads', 'data-quality' => 'leads', 'message-templates' => 'leads', 'message-campaigns' => 'leads', 'messaging' => 'leads', 'inbox' => 'leads', 'communications' => 'leads', 'email-messages' => 'leads', 'saved-views' => 'leads',
        'appointments' => 'visits', 'reservations' => 'reservations', 'properties' => 'properties',
        'projects' => 'projects', 'project-questions' => 'projects', 'companies' => 'companies',
        'campaigns' => 'campaigns', 'campaign-spend' => 'campaigns', 'ad-connections' => 'campaigns', 'creatives' => 'campaigns',
        'creative-drafts' => 'campaigns', 'action-proposals' => 'campaigns', 'agents' => 'campaigns', 'agent-reports' => 'campaigns',
        'client-rules' => 'campaigns', 'conversions' => 'campaigns', 'ad-hierarchy' => 'campaigns', 'ad-kpis' => 'campaigns', 'ad-attribution' => 'campaigns', 'ad-content-compare' => 'campaigns', 'ad-discovery' => 'campaigns', 'ad-detail' => 'campaigns', 'digest-centre' => 'reports_share',
        'tracking' => 'tracking', 'partners' => 'partners', 'reports' => 'analytics', 'report-shares' => 'reports_share', 'report-layouts' => 'reports_share', 'report-schedules' => 'reports_share', 'email-deliveries' => 'reports_share',
        'automation' => 'automation', 'scheduled-actions' => 'automation',
        'integrations' => 'integrations', 'api-keys' => 'integrations', 'assistant-approval' => 'integrations', 'webhook-subscriptions' => 'integrations', 'webhook-deliveries' => 'integrations', 'webhook-endpoints' => 'integrations', 'webhook-logs' => 'integrations',
        'users' => 'users', 'invitations' => 'users', 'access' => 'users', 'settings' => 'settings', 'readiness' => 'settings', 'onboarding' => 'settings', 'demo' => 'settings',
    ];

    /**
     * The exact reads and previews of the email studio that the screen's own permission (`automation.view`) also opens.
     * The screen (`/emails`) is gated in the app by `automation.view`, while these routes are filed under leads. Only
     * what carries no customer's name, address or number is listed: saved messages and their gallery, campaigns
     * (counts and delivery numbers), the sender check, delivery numbers, the centre's counts, and drafts previewed on
     * sample data. The email log, the leads behind a failure and every send, write or approval are not here: they need
     * what they always needed. A preview that names a lead is checked against `leads.view` in the controller.
     *
     * @return list<string>
     */
    public static function alsoGrantedBy(Request $request): array
    {
        $path = trim(preg_replace('#^api/v1/#', '', $request->path()), '/');

        $reads = ['message-templates', 'message-templates/library', 'message-templates/gallery', 'message-campaigns', 'messaging/sender-domain', 'messaging/delivery',
            'communications/channels', 'communications/centre', 'communications/funnel',
            // Two Settings reads that belong to running messaging (owner decision, 27 Dec): the auto-replies and the mail DNS check.
            'settings/inbox-auto-replies', 'readiness/email-dns'];
        $previews = ['message-templates/preview', 'message-templates/preview-text', 'message-campaigns/audience'];

        $allowed = (($request->isMethod('GET') || $request->isMethod('HEAD')) && (in_array($path, $reads, true) || preg_match('#^message-campaigns/[0-9a-f-]{36}/report$#', $path) === 1))
            || ($request->isMethod('POST') && in_array($path, $previews, true));

        // Campaigns are written and read by people who see every lead (MessageCampaignController::guard): an audience count
        // and a delivery report span the whole company, so the screen's permission opens them only for such a person. For
        // someone limited to their own leads this answers 403 here, the same as the controller would, instead of passing
        // the gate and then failing inside it.
        if (str_starts_with($path, 'message-campaigns') && ! ($request->user()?->seesAllLeads() ?? false)) {
            return [];
        }

        // The same for what the controllers answer only to someone who sees every lead: the installable libraries and the
        // sender check (MessageTemplatePolicy::create / viewInactive). The gate refuses them for a narrow role itself.
        if (in_array($path, ['message-templates/library', 'message-templates/gallery', 'messaging/sender-domain'], true) && ! ($request->user()?->seesAllLeads() ?? false)) {
            return [];
        }

        // The communications centre is not for an external collaborator (CommunicationsController), whatever the studio grants.
        if (str_starts_with($path, 'communications/') && ($request->user()?->isExternal() ?? true)) {
            return [];
        }

        // The qualification criteria are read by whoever works leads; changing them stays with `settings`.
        if (($request->isMethod('GET') || $request->isMethod('HEAD')) && $path === 'settings/qualification-rules') {
            return ['leads.execute'];
        }

        return $allowed ? ['automation.view'] : [];
    }

    /**
     * The sales rep is decided by a long-standing policy, not by the table, so the Settings screens are closed to them here:
     * everything under `settings/` and `readiness/` except reading the qualification criteria they work by.
     */
    public static function closedToRep(Request $request): bool
    {
        $path = trim(preg_replace('#^api/v1/#', '', $request->path()), '/');

        if (! ($path === 'settings' || str_starts_with($path, 'settings/') || $path === 'readiness' || str_starts_with($path, 'readiness/'))) {
            return false;
        }

        return ! ($request->isMethod('GET') && $path === 'settings/qualification-rules');
    }

    /** @return string|null "resource.action", or null for a path no area claims; '' for an open one */
    public static function for(Request $request): ?string
    {
        $path = trim(preg_replace('#^api/v1/#', '', $request->path()), '/');

        foreach (self::OPEN as $open) {
            if ($path === $open || str_starts_with($path, $open.'/')) {
                return '';
            }
        }

        $segments = explode('/', $path);
        $area = self::AREAS[$segments[0]] ?? null;
        $last = end($segments);

        // A project's own sub-resources belong to the thing they configure.
        if ($segments[0] === 'projects' && isset($segments[2])) {
            $area = match ($segments[2]) {
                'thresholds', 'scoring', 'automation-pack', 'questions' => 'automation',
                'properties' => 'properties',
                // A project's lead sources are its pages, links and forms: tracking, wherever the screen sits.
                'lead-sources' => 'tracking',
                default => 'projects',
            };
        }

        // The pickers that fill a dropdown are part of working a lead, not of managing users.
        if ($path === 'users/assignable') {
            $area = 'leads';
        }

        if ($segments[0] === 'leads' && ($segments[1] ?? null) === 'saved-views') {
            $area = 'leads';
        }

        // How platforms are doing and who gets the credit are analyses, not links: they take the analytics permission.
        if ($segments[0] === 'tracking' && in_array($segments[1] ?? '', ['health', 'attribution'], true)) {
            $area = 'analytics';
        }

        if ($area === null) {
            return null;
        }

        $method = $request->method();

        // The work queue is a tool for working leads: reading it takes the same permission as acting in it.
        if ($segments[0] === 'work') {
            return 'leads.execute';
        }

        $action = match (true) {
            $method === 'GET' && $last === 'export' => 'export',
            $method === 'GET' || $method === 'HEAD' => 'view',
            // Counting who a campaign would reach is a read that takes a body; it changes nothing, so reading is enough.
            $method === 'POST' && in_array($last, ['audience', 'preview'], true) => 'view',
            // Filing a recommendation queues a proposal and sends nothing; the controller already limits it to people who see every
            // lead and are not external. Approving and running keep their own permissions.
            $method === 'POST' && $segments[0] === 'recommended-actions' && count($segments) === 1 => 'view',
            $method === 'DELETE' => 'disable',
            // Putting a held-back outcome back in the queue is working the campaign, not creating one.
            $method === 'POST' && $segments[0] === 'conversions' && $last === 'retry' => 'execute',
            in_array($last, ['approve', 'reject'], true) => 'approve',
            $area === 'reports_share' && in_array($last, ['revoke', 'regenerate', 'email', 'whatsapp'], true) => 'share',
            // POST /leads makes one; POST on anything under a lead works it.
            $method === 'POST' && $area === 'leads' && ($segments[0] === 'leads' && count($segments) === 1) => 'create',
            $method === 'POST' && in_array($last, ['sync', 'run', 'generate', 'test', 'commission', 'simulate', 'process', 'convert', 'confirm', 'cancel', 'extend', 'release', 'transition', 'outcome', 'assign', 'status', 'temperature', 'interest', 'contact', 'notes', 'messages', 'emails', 'merge', 'pause', 'resume', 'stop', 'reschedule', 'share', 'send', 'duplicate', 'operate', 'email'], true) => $area === 'leads' ? 'execute' : (in_array($area, ['visits', 'reservations'], true) ? 'edit' : 'execute'),
            $method === 'POST' && $area === 'leads' => 'execute',
            $method === 'POST' => 'create',
            default => 'edit',
        };

        return "{$area}.{$action}";
    }
}
