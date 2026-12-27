<?php

namespace App\Domain\Sheets;

use App\DataTransferObjects\IncomingLead;
use App\DataTransferObjects\IngestionResult;
use App\Domain\Notifications\ImportantAlerts;
use App\Enums\IntegrationProvider;
use App\Models\Project;
use App\Models\SheetSource;
use App\Models\SheetSyncRun;
use App\Models\Tenant;
use App\Services\Integrations\LeadPuller;
use App\Services\Leads\LeadIngestionService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * Turning rows into leads, through the same door as everything else.
 *
 * Every row goes to `LeadIngestionService` — the same call a Meta webhook
 * makes. That is the whole design: a lead from a sheet is deduplicated,
 * attributed, scored, assigned and followed up exactly like a lead from an ad,
 * because a second pipeline would be a second set of rules to keep in step and
 * the first thing to drift would be deduplication.
 *
 * Two kinds of failure, kept apart, because they need opposite handling:
 *
 *   - **A row that can never work** — no phone, an unreadable number, a name
 *     where a number should be. Recorded, counted, and the cursor moves past
 *     it. Otherwise every sync for the rest of the year stops at row 41.
 *   - **A failure that is ours** — the API, the database, an expired grant.
 *     The run stops where it is and the cursor stays, so the next sync picks
 *     up the rows nobody has read yet.
 */
class SheetImporter
{
    /** Rows per request. Google allows far more; a smaller batch fails smaller. */
    private const BATCH = 200;

    /** A ceiling per run, so a first import of 40,000 rows cannot run for an hour. */
    private const MAX_ROWS_PER_RUN = 2_000;

    public function __construct(
        private readonly SheetReader $reader,
        private readonly LeadIngestionService $ingestion,
        private readonly ColumnMapper $mapper,
    ) {}

    public function sync(SheetSource $source, Tenant $tenant, string $trigger = 'scheduled'): SheetSyncRun
    {
        /*
         * The column has a database default, which does not reach a model that
         * was created without naming it — so a source that has never synced
         * arrives here with a null cursor and would insert one.
         */
        $startedAt = (int) ($source->cursor_row ?? 0);

        $run = SheetSyncRun::create([
            'sheet_source_id' => $source->id,
            'trigger' => $trigger,
            'status' => SheetSyncRun::RUNNING,
            'cursor_before' => $startedAt,
            'cursor_after' => $startedAt,
            'started_at' => now(),
        ]);

        $connection = $source->connection;

        if (! $connection) {
            return $this->finish($run, $source, 'not_connected');
        }

        $headers = $this->reader->headers($connection, $source->spreadsheet_id, $source->sheet_name, $source->header_row);

        if ($headers['error'] !== null) {
            return $this->finish($run, $source, $headers['error']);
        }

        if ($headers['headers'] === []) {
            // A tab with no header row cannot be mapped onto anything, and
            // importing it positionally would invent meanings for columns.
            return $this->finish($run, $source, 'no_headers');
        }

        $this->resolveMapping($source, $connection, $headers['headers']);

        if (! $this->canMakeLeads($source)) {
            // Neither a phone nor an email column — nothing here can become a
            // lead, and importing names alone would fill the list with people
            // nobody can reach.
            return $this->finish($run, $source, 'no_contact_column');
        }

        $columns = array_flip($headers['headers']);

        /*
         * A phone or email column the mapping names but the sheet no longer has — somebody renamed it. Every row
         * would then arrive without a number and be refused one by one, a page of "no phone" for a column that is
         * only called something else. One named error instead, with the missing header, and the cursor stays put
         * so nothing is skipped once the name or the mapping is put right.
         */
        $missing = $this->missingContactHeaders($source, $columns);

        if ($missing !== []) {
            $this->apply(
                $run,
                $source,
                $startedAt,
                ['seen' => 0, 'imported' => 0, 'duplicates' => 0, 'failed' => 0],
                array_map(fn ($header) => ['row' => (int) ($source->header_row ?? 1), 'reason' => $header], $missing),
            );

            return $this->finish($run, $source, 'mapped_column_missing');
        }

        $cursor = $startedAt;
        $failures = [];
        $counts = ['seen' => 0, 'imported' => 0, 'duplicates' => 0, 'failed' => 0];
        $lastRow = null;

        /*
         * Rows deleted above the place we stopped slide the rows below them up, so the customers who were added
         * after the delete land at or above the cursor and are never read: a silent loss. The row at the cursor is
         * remembered by its contact cells; if it is not the same row any more, the sheet changed under us and the
         * read starts again from the top. Phone matching makes the second read harmless: a known number is a
         * duplicate, not a second lead.
         */
        if ($cursor > (int) ($source->header_row ?? 1) && filled($source->mapping_meta['cursor_fp'] ?? null)) {
            $probe = $this->reader->rows($connection, $source->spreadsheet_id, $source->sheet_name, $cursor, 1);

            if ($probe['error'] !== null) {
                return $this->finish($run, $source, $probe['error']);
            }

            if ($this->fingerprint($source, $columns, $probe['rows'][0] ?? null) !== $source->mapping_meta['cursor_fp']) {
                $cursor = (int) ($source->header_row ?? 1);
            }
        }

        while ($counts['seen'] < self::MAX_ROWS_PER_RUN) {
            $from = max($cursor, (int) ($source->header_row ?? 1)) + 1;
            $batch = $this->reader->rows($connection, $source->spreadsheet_id, $source->sheet_name, $from, self::BATCH);

            if ($batch['error'] !== null) {
                // Ours, not the sheet's: stop here and keep the cursor, so the
                // rows nobody has read yet are read next time.
                $this->apply($run, $source, $cursor, $counts, $failures);

                return $this->finish($run, $source, $batch['error']);
            }

            if ($batch['rows'] === []) {
                break;
            }

            foreach ($batch['rows'] as $offset => $row) {
                $rowNumber = $from + $offset;
                $counts['seen']++;

                /*
                 * A blank row in the middle of a sheet is normal — somebody
                 * left a gap — and is not a failure. The cursor still moves, so
                 * the gap is crossed rather than re-read forever.
                 */
                if ($this->isBlank($row)) {
                    $cursor = $rowNumber;
                    $lastRow = $row;

                    continue;
                }

                try {
                    $result = $this->importRow($source, $tenant, $columns, $row, $rowNumber);
                } catch (\Throwable $e) {
                    /*
                     * Ours. The row is not at fault, so it is left unread and
                     * the run ends here rather than marking a customer's lead
                     * as rejected because our database was busy.
                     */
                    Log::error('sheets.row_failed', [
                        'source' => $source->uuid,
                        'row' => $rowNumber,
                        'exception' => $e::class,
                    ]);

                    $this->apply($run, $source, $cursor, $counts, $failures);

                    return $this->finish($run, $source, 'import_failed');
                }

                $cursor = $rowNumber;
                $lastRow = $row;

                match (true) {
                    $result->isDuplicate() => $counts['duplicates']++,
                    $result->wasAccepted() => $counts['imported']++,
                    default => $this->recordFailure($counts, $failures, $rowNumber, $result->reason ?? 'rejected'),
                };
            }

            if (count($batch['rows']) < self::BATCH) {
                break;
            }
        }

        $this->apply($run, $source, $cursor, $counts, $failures);
        $this->rememberCursorRow($source, $columns, $lastRow, $cursor, $startedAt);

        return $this->finish($run, $source, null);
    }

    /** The mapped phone or email headers that are not in the sheet any more. */
    private function missingContactHeaders(SheetSource $source, array $columns): array
    {
        $missing = [];

        foreach (['phone', 'email'] as $field) {
            // What a person chose counts even when the guess has already dropped it for being gone.
            foreach ([$source->mapping_overrides[$field] ?? null, $source->mapping[$field] ?? null] as $header) {
                if (filled($header) && ! array_key_exists($header, $columns)) {
                    $missing[(string) $header] = (string) $header;
                }
            }
        }

        return array_values($missing);
    }

    /** What identifies the row at the cursor: its phone and email cells, nothing else, so a note edited later is not a change. */
    private function fingerprint(SheetSource $source, array $columns, ?array $row): string
    {
        $cells = [];

        foreach (['phone', 'email'] as $field) {
            $header = $source->mapping[$field] ?? null;
            $index = filled($header) ? ($columns[$header] ?? null) : null;
            $cells[] = $index === null ? '' : trim((string) ($row[$index] ?? ''));
        }

        return md5(json_encode($cells));
    }

    private function rememberCursorRow(SheetSource $source, array $columns, ?array $lastRow, int $cursor, int $startedAt): void
    {
        // Nothing was read and the cursor did not move: what was remembered still stands.
        if ($lastRow === null && $cursor === $startedAt) {
            return;
        }

        $meta = $source->mapping_meta ?? [];
        $meta['cursor_fp'] = $this->fingerprint($source, $columns, $lastRow);
        $source->forceFill(['mapping_meta' => $meta])->save();
    }

    /**
     * The mapping this sync uses, worked out again only when the header row
     * changed.
     *
     * A sheet grows columns — a new question on the form, a column somebody
     * added for notes — and the mapping has to follow without anybody opening
     * a screen. What a person chose is passed in as an override and survives
     * the re-guess untouched.
     */
    public function resolveMapping(SheetSource $source, $connection, array $headers): void
    {
        $signature = md5(json_encode($headers));
        $meta = $source->mapping_meta ?? [];

        if (($meta['signature'] ?? null) === $signature && filled($source->mapping)) {
            return;
        }

        // A mapping somebody wrote by hand before there was a guess is a choice.
        if ($source->mapping_overrides === null && $meta === [] && filled($source->mapping)) {
            $source->mapping_overrides = $source->mapping;
        }

        $headerRow = (int) ($source->header_row ?? 1);
        $sample = $this->reader->rows($connection, $source->spreadsheet_id, $source->sheet_name, $headerRow + 1, 10);
        $result = $this->mapper->map($headers, $sample['rows'] ?? [], $source->mapping_overrides ?? []);

        $source->forceFill([
            'mapping_overrides' => $source->mapping_overrides,
            'mapping' => $result['mapping'],
            'mapping_meta' => [
                'signature' => $signature,
                'headers' => array_values($headers),
                'confidence' => $result['confidence'],
                'ambiguous' => $result['ambiguous'],
                'custom' => $result['custom'],
                'cursor_fp' => $meta['cursor_fp'] ?? null,
                'mapped_at' => now()->toIso8601String(),
            ],
        ])->save();
    }

    private function canMakeLeads(SheetSource $source): bool
    {
        return $source->canMakeLeads();
    }

    /**
     * One row, mapped and sent through the ordinary pipeline.
     *
     * The provider is recorded as Google Sheets so attribution says where the
     * lead came from, while the *platform* comes from the sheet when it says
     * one — a sheet of Meta leads somebody exported is still Meta's lead.
     *
     * Nothing in the row is dropped: known columns become fields, every other
     * column becomes a custom field under its own header, and the whole row —
     * header by header — is kept as the lead's raw payload.
     */
    private function importRow(SheetSource $source, Tenant $tenant, array $columns, array $row, int $rowNumber): IngestionResult
    {
        $mapped = [];

        foreach ($source->mapping ?? [] as $field => $header) {
            if (! in_array($field, SheetSource::MAPPABLE, true) || blank($header)) {
                continue;
            }

            $index = $columns[$header] ?? null;

            // Google omits trailing empty cells rather than padding them, so a
            // row whose last columns are blank arrives short.
            $value = $index === null ? null : ($row[$index] ?? null);

            if (filled($value)) {
                $mapped[$field] = trim((string) $value);
            }
        }

        $raw = [];

        foreach ($columns as $header => $index) {
            $raw[$header] = isset($row[$index]) ? (string) $row[$index] : null;
        }

        $custom = [];
        $labels = [];

        foreach (($source->mapping_meta['custom'] ?? []) as $header => $key) {
            $value = $raw[$header] ?? null;

            if (filled($value)) {
                $custom[$key] = trim((string) $value);
                $labels[$key] = $header;
            }
        }

        // Meta writes "p:+9665…" in its phone column; the prefix is not a digit
        // and not part of the number.
        if (isset($mapped['phone'])) {
            $mapped['phone'] = preg_replace('/^p:\s*/i', '', $mapped['phone']);
        }

        // A sheet that carries UTM columns or a click id keeps them whatever the mapping did with the same header
        // (`utm_campaign` is also the campaign's name): the lead records what the sheet really said.
        foreach ($raw as $header => $value) {
            $key = ColumnMapper::normalise((string) $header);

            if (filled($value) && in_array($key, ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'fbclid', 'ttclid', 'sccid', 'click_id'], true) && ! isset($mapped[$key])) {
                $mapped[$key] = trim((string) $value);
            }
        }

        $defaults = $source->defaults ?? [];

        $mapped['platform'] = $this->platform($mapped['platform'] ?? null)
            ?? ($defaults['platform'] ?? null)
            ?? $this->platform($source->spreadsheet_name.' '.$source->sheet_name);
        $mapped['campaign_name'] = $mapped['campaign_name'] ?? ($defaults['campaign_name'] ?? null);

        /*
         * The platform's own lead id identifies the lead when the sheet carries
         * one, so the same lead arriving through the API later is the same
         * lead. Otherwise the sheet, the row and the row's contact do: re-importing after somebody
         * widens the mapping must not create a second copy of row 41. The contact is part of it because a
         * row number alone is not a person — delete a row and the customer added next takes its number, and
         * would be taken for the one who used to sit there and never become a lead.
         */
        $providerLeadId = filled($mapped['lead_id'] ?? null)
            ? (string) $mapped['lead_id']
            : $source->spreadsheet_id.':'.$source->sheet_name.':'.$rowNumber.':'.substr(md5(($mapped['phone'] ?? '').'|'.($mapped['email'] ?? '')), 0, 8);

        $submittedAt = $this->submittedAt($mapped['submitted_at'] ?? null);

        unset($mapped['lead_id'], $mapped['submitted_at'], $mapped['project']);

        $incoming = IncomingLead::fromArray(
            IntegrationProvider::GoogleSheets,
            array_filter($mapped, fn ($value) => $value !== null) + [
                'provider_lead_id' => $providerLeadId,
                'project_id' => $this->projectFor($source, $raw, $mapped),
                'custom' => $custom,
                'custom_labels' => $labels,
            ],
            ['sheet' => $source->spreadsheet_name ?? $source->spreadsheet_id, 'tab' => $source->sheet_name, 'row' => $rowNumber, 'values' => $raw],
        );

        // A row the sheet dated more than a week ago is history, like an old lead pulled from an ad platform:
        // filed under the day it was really made and kept out of the response-time measures.
        return $this->ingestion->ingest($tenant, $incoming, $submittedAt?->lt(now()->subDays(LeadPuller::HISTORY_AFTER_DAYS)) ? $submittedAt : null);
    }

    /** The date the sheet gives for a row, or null when it is missing, unreadable or in the future. */
    private function submittedAt(mixed $value): ?CarbonInterface
    {
        $text = trim(strtr((string) $value, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']));

        if ($text === '') {
            return null;
        }

        try {
            $at = Carbon::parse($text);
        } catch (\Throwable) {
            return null;
        }

        return $at->isFuture() ? null : $at;
    }

    /** A platform from whatever the sheet calls it: `fb`, `ig`, `TikTok Leads`. */
    private function platform(?string $value): ?string
    {
        $value = mb_strtolower(trim((string) $value));

        return match (true) {
            $value === '' => null,
            (bool) preg_match('/tik\s*tok|تيك\s*توك/u', $value) => 'tiktok',
            (bool) preg_match('/snap|سناب/u', $value) => 'snapchat',
            (bool) preg_match('/linkedin|لينكد/u', $value) => 'linkedin',
            (bool) preg_match('/google|جوجل|قوقل/u', $value) => 'google_ads',
            (bool) preg_match('/^(ig|instagram)$|انستقرام|انستغرام/u', $value) => 'instagram',
            (bool) preg_match('/^(fb|facebook)$|فيسبوك|فيس بوك/u', $value) => 'facebook',
            (bool) preg_match('/\b(meta|facebook|instagram)\b|ميتا/u', $value) => 'meta',
            default => null,
        };
    }

    /**
     * The project this lead belongs to.
     *
     * In order: a project the row names; a project whose name appears in the
     * campaign, ad set, ad or form the lead came through (a campaign called
     * "Riyadh Gardens – Sept" is Riyadh Gardens' lead); the source's default.
     * A sheet with a project column covers several projects, and stamping them
     * all with one would put every lead on the wrong team.
     */
    private function projectFor(SheetSource $source, array $raw, array $mapped): ?int
    {
        $projects = Project::query()->get(['id', 'name']);

        $named = ($source->mapping['project'] ?? null) ? ($raw[$source->mapping['project']] ?? null) : null;

        if (filled($named)) {
            $wanted = ColumnMapper::normalise((string) $named);

            foreach ($projects as $project) {
                if (ColumnMapper::normalise($project->name) === $wanted) {
                    return $project->id;
                }
            }
        }

        $context = ColumnMapper::normalise(implode(' ', array_filter([
            $mapped['campaign_name'] ?? null,
            $mapped['adset_name'] ?? null,
            $mapped['ad_name'] ?? null,
            $mapped['form_name'] ?? null,
            $named,
        ])));

        if ($context !== '') {
            // Longest name first, so "Gardens Phase 2" wins over "Gardens".
            foreach ($projects->sortByDesc(fn ($p) => mb_strlen($p->name)) as $project) {
                $name = ColumnMapper::normalise($project->name);

                if (mb_strlen($name) >= 3 && preg_match('/(^|_)'.preg_quote($name, '/').'(_|$)/u', $context)) {
                    return $project->id;
                }
            }
        }

        return $source->defaults['project_id'] ?? null;
    }

    private function isBlank(array $row): bool
    {
        foreach ($row as $cell) {
            if (filled($cell)) {
                return false;
            }
        }

        return true;
    }

    private function recordFailure(array &$counts, array &$failures, int $rowNumber, string $reason): void
    {
        $counts['failed']++;

        // Capped: enough to fix the sheet, not enough to become a copy of the
        // rows that were refused.
        if (count($failures) < SheetSyncRun::MAX_RECORDED_FAILURES) {
            $failures[] = ['row' => $rowNumber, 'reason' => $reason];
        }
    }

    private function apply(SheetSyncRun $run, SheetSource $source, int $cursor, array $counts, array $failures): void
    {
        $run->forceFill([
            'rows_seen' => $counts['seen'],
            'imported' => $counts['imported'],
            'duplicates' => $counts['duplicates'],
            'failed' => $counts['failed'],
            'cursor_after' => $cursor,
            'failures' => $failures ?: null,
        ])->save();

        $source->forceFill(['cursor_row' => $cursor])->save();
    }

    private function finish(SheetSyncRun $run, SheetSource $source, ?string $error): SheetSyncRun
    {
        if ($error !== null) {
            ImportantAlerts::integrationFailure((int) $source->tenant_id, 'sheets_sync_failed', 'sheet:'.$source->id, ['source_name' => $source->name ?? $source->sheet_name]);
        }

        if ($error === null) {
            ImportantAlerts::integrationRecovered((int) $source->tenant_id, 'sheets_sync_failed', 'sheet:'.$source->id);
        }

        $run->forceFill([
            'status' => $error === null ? SheetSyncRun::COMPLETED : SheetSyncRun::FAILED,
            'error' => $error,
            'finished_at' => now(),
        ])->save();

        $source->forceFill([
            'last_synced_at' => now(),
            'last_error' => $error,
        ])->save();

        return $run->refresh();
    }
}
