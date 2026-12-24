<?php

namespace App\Console\Commands;

use App\Domain\Sequences\ContactSequenceEngine;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/**
 * Every five minutes: the contact-attempt steps that were due and nobody acted on become "missed" and reach a
 * manager; runs whose sequence was switched off or whose lead is finished are closed. Idempotent per step, so a
 * sweep that runs twice, or races an event, does each thing once.
 */
class SweepContactSequences extends Command
{
    protected $signature = 'leadflow:sweep-contact-sequences';

    protected $description = 'Escalate missed contact attempts and close finished contact sequences';

    public function handle(ContactSequenceEngine $engine, TenantContext $context): int
    {
        $totals = ['missed' => 0, 'exhausted' => 0, 'stopped' => 0, 'failed' => 0];

        $context->withoutScope(fn () => Tenant::where('is_active', true)->with('settings')->get())
            ->each(function (Tenant $tenant) use ($engine, &$totals) {
                try {
                    foreach ($engine->sweep($tenant) as $key => $value) {
                        $totals[$key] += $value;
                    }
                } catch (\Throwable $e) {
                    $this->error("Tenant {$tenant->slug}: {$e->getMessage()}");
                    report($e);
                }
            });

        $this->info(sprintf('Contact sequences: missed=%d exhausted=%d stopped=%d failed=%d', $totals['missed'], $totals['exhausted'], $totals['stopped'], $totals['failed']));

        return self::SUCCESS;
    }
}
