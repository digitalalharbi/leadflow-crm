<?php

/*
 * Platform-wide API credentials. Tenants can override per-integration; when both
 * are empty the provider runs in sandbox mode and the Integrations page shows
 * "configuration required" instead of failing. See EXTERNAL_SETUP.md.
 */
return [
    'meta' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'verify_token' => env('META_VERIFY_TOKEN'),
        // Pinned, as every other Meta call in the product is, so an upgrade is a decision rather than a surprise.
        'graph_version' => 'v21.0',
    ],
    // X signs with OAuth 1.0a: the app's consumer pair is the platform's (console); each workspace approves to get its own access pair.
    'x' => [
        'consumer_key' => env('X_CONSUMER_KEY'),
        'consumer_secret' => env('X_CONSUMER_SECRET'),
    ],
    'tiktok' => [
        'app_id' => env('TIKTOK_APP_ID'),
        'app_secret' => env('TIKTOK_APP_SECRET'),
    ],
    'google_ads' => [
        'client_id' => env('GOOGLE_ADS_CLIENT_ID'),
        'client_secret' => env('GOOGLE_ADS_CLIENT_SECRET'),
        'developer_token' => env('GOOGLE_ADS_DEVELOPER_TOKEN'),
    ],
    'google_sheets' => [
        'client_id' => env('GOOGLE_SHEETS_CLIENT_ID'),
        'client_secret' => env('GOOGLE_SHEETS_CLIENT_SECRET'),

        /*
         * Google's file picker, which is how a spreadsheet becomes readable
         * under the `drive.file` grant.
         *
         * Two values, both from the same Cloud project as the OAuth client:
         *
         *   - the API key is the picker's "developer key". It is not a secret —
         *     it is sent to the browser — and should be restricted to the app's
         *     origin and to the Picker API in the console.
         *   - the project *number* (not the id) is the picker's app id. Without
         *     it the picker still works and the file it returns is not added to
         *     the grant, so the first read fails with a 404 that looks like a
         *     typo in the sheet id.
         */
        'picker_api_key' => env('GOOGLE_PICKER_API_KEY'),
        'picker_app_id' => env('GOOGLE_PROJECT_NUMBER'),
    ],
    /*
     * Mailbox connections: a workspace sends and reads its email through its own Gmail or Outlook account.
     *
     * Their own OAuth apps, separate from the Sheets one: Gmail's scopes are restricted and are reviewed by Google
     * per app, and Microsoft's app lives in the platform owner's Entra tenant. Entered in the platform console.
     * `tenant` is Entra's authority: `common` takes work and personal accounts alike.
     */
    'mailbox_google' => [
        'client_id' => env('MAILBOX_GOOGLE_CLIENT_ID'),
        'client_secret' => env('MAILBOX_GOOGLE_CLIENT_SECRET'),
    ],
    'mailbox_microsoft' => [
        'client_id' => env('MAILBOX_MICROSOFT_CLIENT_ID'),
        'client_secret' => env('MAILBOX_MICROSOFT_CLIENT_SECRET'),
        'tenant' => env('MAILBOX_MICROSOFT_TENANT', 'common'),
    ],
    'linkedin' => [
        'client_id' => env('LINKEDIN_CLIENT_ID'),
        'client_secret' => env('LINKEDIN_CLIENT_SECRET'),
        'lead_sync' => (bool) env('LINKEDIN_LEAD_SYNC', false),
        // The dated REST API version header LinkedIn requires on /rest calls.
        'api_version' => env('LINKEDIN_API_VERSION', '202506'),
    ],
    'snapchat' => [
        'client_id' => env('SNAPCHAT_CLIENT_ID'),
        'client_secret' => env('SNAPCHAT_CLIENT_SECRET'),
    ],
    /*
     * Credential-stuffing guard. Deliberately low by default. Raise it only in
     * an environment where an automated suite signs in repeatedly — never in
     * production.
     */
    /*
     * General API throttle, applied to every authenticated endpoint. Keyed per
     * user when authenticated, per IP otherwise. Configurable because a browser
     * suite drives hundreds of requests a minute from one address.
     */
    'api' => [
        'per_minute' => (int) env('API_RATE_LIMIT_PER_MINUTE', 120),
    ],

    'login' => [
        'per_email_per_minute' => (int) env('LOGIN_RATE_LIMIT_PER_MINUTE', 5),
        'per_ip_per_minute' => (int) env('LOGIN_RATE_LIMIT_PER_IP_PER_MINUTE', 20),
        // One address from anywhere: guessing spread across many addresses still meets this.
        'per_account_per_quarter_hour' => (int) env('LOGIN_RATE_LIMIT_PER_ACCOUNT_PER_15_MINUTES', 50),
    ],

    /*
     * WhatsApp callbacks are far chattier than lead ingestion — a single
     * conversation produces a message plus sent, delivered and read receipts —
     * and they arrive from Meta's own address range, so the meaningful bucket
     * is the phone number, not the caller.
     */
    'whatsapp' => [
        'per_number_per_minute' => (int) env('WHATSAPP_RATE_LIMIT_PER_NUMBER', 600),
        'per_ip_per_minute' => (int) env('WHATSAPP_RATE_LIMIT_PER_IP', 3000),

        /*
         * Outbound, per conversation. Generous enough that a rep in a live
         * exchange never notices, and low enough that a stuck client or a
         * stolen token cannot turn one buyer into a complaint — and a reported
         * number is the end of this channel for the tenant who owns it.
         */
        'messages_per_lead_per_minute' => (int) env('WHATSAPP_MESSAGES_PER_LEAD', 10),
    ],

    /*
     * Where a browser is sent back to after an external consent screen.
     *
     * The API and the interface are one origin in production and two in
     * development, and the OAuth callback is the one place that difference
     * escapes the proxy: Google redirects the browser itself, so it lands on
     * the API and has to be forwarded to wherever the app actually is.
     */
    'app_url' => env('FRONTEND_URL', env('APP_URL', 'http://localhost')),

    /*
    | History import ledger. Only the workspaces listed here (slugs, comma separated) may analyse, approve and roll back a
    | history import. Empty by default: no workspace, and in particular no customer's real workspace, until the platform owner
    | names an isolated test workspace.
    */
    'history_import' => [
        'workspaces' => array_values(array_filter(array_map('trim', explode(',', (string) env('HISTORY_IMPORT_WORKSPACES', ''))))),
    ],

    'webhooks' => [
        'max_body_bytes' => (int) env('WEBHOOK_MAX_BODY_BYTES', 65536),
        'rate_limit_per_minute' => (int) env('WEBHOOK_RATE_LIMIT_PER_MINUTE', 120),
        // How old the timestamp of a signed delivery may be (Snapchat). Older is refused as a replay; the lead id still makes a retry inside it one lead.
        'max_age_seconds' => (int) env('WEBHOOK_MAX_AGE_SECONDS', 604800),
    ],
    /*
     * Sending sales outcomes (qualified / appointment / sale) back to an ad platform. Off everywhere until the owner
     * has confirmed, per platform, that the platform officially accepts that event for the account type in use
     * (AWAITING_PROVIDER_APPROVAL). The console switch `outcome_feedback.<platform>` feeds these.
     */
    'outcome_feedback' => [
        'meta' => (bool) env('OUTCOME_FEEDBACK_META', false),
        'google_ads' => (bool) env('OUTCOME_FEEDBACK_GOOGLE_ADS', false),
        'tiktok' => (bool) env('OUTCOME_FEEDBACK_TIKTOK', false),
        'snapchat' => (bool) env('OUTCOME_FEEDBACK_SNAPCHAT', false),
        'linkedin' => (bool) env('OUTCOME_FEEDBACK_LINKEDIN', false),
        'x' => (bool) env('OUTCOME_FEEDBACK_X', false),
    ],

];
