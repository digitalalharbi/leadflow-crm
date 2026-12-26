<?php

namespace App\Console\Commands;

use Database\Seeders\E2EAdviceSeeder;
use Database\Seeders\E2ECampaignsSeeder;
use Database\Seeders\E2ESeeder;
use Database\Seeders\E2EWorkspaceSeeder;
use Illuminate\Console\Command;

/**
 * Resets the E2E fixtures to their known state.
 *
 * Playwright calls this between runs, so a suite always starts from the same
 * data regardless of what a previous run left behind.
 */
class SeedE2E extends Command
{
    protected $signature = 'leadflow:seed-e2e {--with-campaigns : also add the labelled sample campaigns and creatives} {--with-advice : also add one low-quality and one good live campaign, so the campaign-advice list has a campaign, a source and an ad row} {--with-workspace : also add labelled sample partners (and the sample campaigns, so every workspace screen has rows)}';

    protected $description = 'Reset the deterministic end-to-end test fixtures';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Refusing to seed test fixtures in production.');

            return self::FAILURE;
        }

        $this->call('db:seed', ['--class' => E2ESeeder::class, '--force' => true]);

        if ($this->option('with-campaigns') || $this->option('with-workspace')) {
            $this->call('db:seed', ['--class' => E2ECampaignsSeeder::class, '--force' => true]);
        }

        if ($this->option('with-advice')) {
            $this->call('db:seed', ['--class' => E2EAdviceSeeder::class, '--force' => true]);
        }

        if ($this->option('with-workspace')) {
            $this->call('db:seed', ['--class' => E2EWorkspaceSeeder::class, '--force' => true]);
        }

        return self::SUCCESS;
    }
}
