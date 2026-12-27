<?php

return [
    /*
     * The platform owner's sign-in is its own door (/api/v1/platform/auth/login), never a company's. With this on, an
     * owner account without a second factor can sign in only to enrol one; nothing else in the console answers it.
     */
    // Minutes a person would spend on each automated action. Only ever shown as an estimate.
    'manual_action_minutes' => ['assign' => 2, 'schedule_follow_up' => 2, 'create_call_task' => 2, 'create_task' => 2, 'notify' => 1, 'escalate_sla' => 3, 'add_tag' => 1, 'change_stage' => 1, 'stop_follow_ups' => 2, 'send_whatsapp' => 2, 'send_email' => 2, 'add_note' => 1],

    // Seconds the automation centre's numbers are reused per workspace and period (0 = never).
    // Days a carried-out proposal is read after (and before): 1 to 30.
    'proposal_outcome_window_days' => (int) env('PROPOSAL_OUTCOME_WINDOW_DAYS', 7),
    // What the AI reply draft shows the model: `conversation` (masked messages and first name; the current behaviour, an owner
    // decision) or `aggregate` (counts and fixed words only; nothing a customer wrote or is called).
    'reply_draft_payload' => env('REPLY_DRAFT_PAYLOAD', 'conversation'),
    'automation_summary_ttl' => (int) env('AUTOMATION_SUMMARY_TTL', 30),

    // The workspace (slug) the marketing site's enquiries become leads in. Unset: the site offers email and phone instead.
    'marketing_workspace' => env('MOHTAM_MARKETING_WORKSPACE'),

    // What reaches outside a company waits for a proven address, once mail really goes out.
    'require_verified_email' => (bool) env('PLATFORM_REQUIRE_VERIFIED_EMAIL', true),

    'require_mfa' => (bool) env('PLATFORM_REQUIRE_MFA', false),

    /* How long a console session lasts before signing in again. */
    'session_hours' => (int) env('PLATFORM_SESSION_HOURS', 12),

    /* A support session inside a company ends on its own after this many minutes. */
    'impersonation_minutes' => (int) env('PLATFORM_IMPERSONATION_MINUTES', 30),

    /* The name an authenticator app shows beside the code. */
    'mfa_issuer' => env('PLATFORM_MFA_ISSUER', 'مهتم'),
];
