<?php

return [
    /*
     * How long raw inbound payloads are kept, in days.
     *
     * These tables hold what a platform actually sent: names, phone numbers,
     * the text of a customer's WhatsApp message. They exist to answer "why did
     * this lead arrive wrong", which is a question asked within days of it
     * arriving — and nothing pruned them, so a workspace a year old was holding
     * a year of customers' messages for a debugging question nobody will ask.
     *
     * Keeping personal data longer than its purpose needs is the part of this
     * that is not merely untidy. The lead itself is untouched: what a customer
     * told the business is the business's record, and this is only the envelope
     * it came in.
     *
     * Thirty days by default. Long enough to investigate an integration that
     * started misbehaving last week, short enough that the envelope is not a
     * second copy of the database.
     */
    'payload_days' => (int) env('RETENTION_PAYLOAD_DAYS', 30),

    /*
     * The tracking hub's delivery log — what was sent to which platform, kept long enough to answer "why did it not get this?"
     * and to audit a month of ad-platform conversions. Ninety days.
     */
    'delivery_days' => (int) env('RETENTION_DELIVERY_DAYS', 90),

    /*
     * Visitor sessions lose what could point at a person — the address hash, the browser, the platform click ids — after this
     * long. Which source the visitor came from stays, because a lead's credit rests on it. A year.
     */
    'session_days' => (int) env('RETENTION_SESSION_DAYS', 365),

    /*
     * The intake ledger keeps its row (what arrived, from where, with what evidence) for as long as the workspace does, because
     * attribution coverage is counted from it. Only the redacted raw payload goes, after this many days. Ninety.
     */
    'intake_payload_days' => (int) env('RETENTION_INTAKE_PAYLOAD_DAYS', 90),

    /*
     * A captured WSLA delivery is a SCRUBBED sample (shape only, never a person), kept for the live test and no longer: hours,
     * not days. The most that is kept per workspace is bounded as well.
     */
    'wsla_capture_hours' => (int) env('WSLA_CAPTURE_RETENTION_HOURS', 48),
    'wsla_capture_max' => (int) env('WSLA_CAPTURE_MAX', 20),

    /*
     * A customer message waiting on the "needs assignment" list holds its text until a person places it. Left alone it is
     * dropped after this many days; the message was still counted, only its text goes.
     */
    'wsla_waiting_days' => (int) env('WSLA_WAITING_RETENTION_DAYS', 30),

    /*
     * The audit trail is never deleted. After this many days a row is COPIED into `audit_logs_archive` (nothing is removed
     * from `audit_logs`). 0 or empty means nothing is copied until the owner picks a window.
     */
    'audit_archive_days' => (int) env('RETENTION_AUDIT_ARCHIVE_DAYS', 0),
];
