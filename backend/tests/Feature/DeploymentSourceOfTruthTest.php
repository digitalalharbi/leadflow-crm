<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Production has one road: PR → CI → develop → main → the "Deploy production" workflow →
 * the server fetches one exact commit from GitHub. These tests hold that shape: a later
 * change that opens a second road (an upload, a deploy from a machine, a develop default,
 * a server tree nobody checks) fails here, in CI, before it can reach a release.
 */
class DeploymentSourceOfTruthTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = dirname(base_path());
    }

    private function sh(string $command, ?string $cwd = null, array $env = []): array
    {
        $process = Process::fromShellCommandline($command, $cwd ?? $this->root, $env === [] ? null : $env);
        $process->run();

        return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
    }

    public function test_the_deploy_path_is_github_only_main_only_and_guarded(): void
    {
        [$code, $output] = $this->sh('scripts/check-deploy-source.sh');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Production can only be released from GitHub', $output);
    }

    public function test_production_cannot_be_deployed_from_a_machine(): void
    {
        $this->assertFileDoesNotExist($this->root.'/scripts/release-production.sh');

        [$code, $output] = $this->sh('scripts/deploy-direct.sh production');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('production is not deployed from a machine', $output);
    }

    public function test_the_workflow_deploys_main_only_and_smoke_tests_after_the_health_check(): void
    {
        $workflow = File::get($this->root.'/.github/workflows/deploy-production.yml');
        $gate = File::get($this->root.'/scripts/vps/leadflow-deploy');

        $this->assertStringContainsString("github.ref == 'refs/heads/main'", $workflow);
        $this->assertStringContainsString('branches: [main]', $workflow);
        $this->assertStringContainsString('DEPLOY_BRANCH=main', $gate);
        $this->assertStringContainsString('leadflow-deploy deploy', $workflow);
        $this->assertStringContainsString('DEPLOY_COMMIT', $workflow);
        $this->assertStringContainsString('ci-is-green.sh', $workflow);
        $this->assertGreaterThan(strpos($workflow, 'Verify production is healthy'), strpos($workflow, 'smoke-production.sh'));
        $this->assertStringNotContainsString('DEPLOY_BRANCH=develop', $workflow);
    }

    private function minutes(string $workflow, string $job): int
    {
        $yaml = File::get($this->root.'/.github/workflows/'.$workflow);
        $this->assertSame(1, preg_match('/^  '.$job.':\n(?:.*\n)*?    timeout-minutes: (\d+)/m', $yaml, $match), "{$workflow} {$job} has no time limit");

        return (int) $match[1];
    }

    /**
     * The three limits were written apart and drifted: the browser suite was cut off at 30 minutes
     * though it needs over two hours, and the gate stopped waiting after 10, so no release could
     * ever deploy — and each looked fine on its own.
     */
    public function test_ci_has_time_to_finish_the_gate_outwaits_ci_and_the_deploy_job_outlasts_both(): void
    {
        $e2e = $this->minutes('e2e-tests.yml', 'e2e');
        // One shard of six: about a sixth of the 96 minutes the whole suite took on one worker, with room for the slowest.
        $this->assertGreaterThanOrEqual(60, $e2e, 'A shard needs about 25-35 minutes; below an hour the limit would cut a slow one off.');
        $this->assertLessThanOrEqual(360, $e2e);

        // Production waits in its own `gate` job (no lock held) and deploys in `deploy`; staging does both in `deploy`.
        foreach (['deploy-production.yml' => 'gate', 'deploy-staging.yml' => 'deploy'] as $workflow => $waiting) {
            $yaml = File::get($this->root.'/.github/workflows/'.$workflow);
            $this->assertSame(1, preg_match('/ci-is-green\.sh "\$\{\{ github\.sha \}\}" (\d+)/', $yaml, $match), $workflow);
            $wait = (int) ceil(((int) $match[1]) / 60);

            $this->assertGreaterThan($e2e, $wait, "{$workflow} stops waiting before CI may finish");
            $this->assertGreaterThanOrEqual($wait + ($waiting === 'gate' ? 5 : 25), $this->minutes($workflow, $waiting), "{$workflow} leaves no time after waiting");
            $this->assertLessThanOrEqual(360, $this->minutes($workflow, $waiting), 'GitHub stops a job at six hours.');
        }

        $this->assertGreaterThanOrEqual(25, $this->minutes('deploy-production.yml', 'deploy'), 'The deploy, health and smoke need time.');
    }

    public function test_a_newer_push_to_main_never_cancels_ci_or_a_deploy_in_flight_and_queued_deploys_collapse_to_the_newest(): void
    {
        $ci = File::get($this->root.'/.github/workflows/ci.yml');
        $prod = File::get($this->root.'/.github/workflows/deploy-production.yml');

        // CI: one group per main commit, never cancelled; pull requests and develop still cancel the superseded run.
        $this->assertStringContainsString("group: ci-\${{ github.ref == 'refs/heads/main' && github.sha || github.ref }}", $ci);
        $this->assertStringContainsString("cancel-in-progress: \${{ github.ref != 'refs/heads/main' }}", $ci);

        // Deploy: the lock belongs to the job that touches the server, not to the workflow that waits for CI.
        $this->assertDoesNotMatchRegularExpression('/^concurrency:/m', $prod, 'A workflow-level lock makes every run wait behind one that is only waiting for CI.');
        $this->assertSame(1, preg_match('/^  deploy:\n(?:.*\n)*?    concurrency:\n      group: deploy-production\n      cancel-in-progress: false/m', $prod), 'The deploy job holds the lock and is never cancelled.');
        $this->assertSame(1, preg_match('/^  gate:\n(?:.*\n)*?    timeout-minutes: \d+/m', $prod));
        $this->assertDoesNotMatchRegularExpression('/^  gate:\n(?:.*\n)*?    concurrency:(?:.*\n)*?  deploy:/m', $prod, 'The CI gate must not hold the deploy lock.');
        $this->assertStringContainsString('CI_GATE_BRANCH: main', $prod);
        $this->assertStringContainsString("needs.gate.outputs.proceed == 'true'", $prod);
        $this->assertStringContainsString('Is this still the newest main commit?', $prod);
        $this->assertGreaterThan(strpos($prod, 'Is this still the newest main commit?'), strpos($prod, 'leadflow-deploy deploy'));
        $this->assertStringContainsString('deploy-evidence.sh', $prod);
    }

    public function test_the_deploy_evidence_is_one_read_and_never_says_pass_for_what_was_not_printed(): void
    {
        $dir = sys_get_temp_dir().'/evidence-'.uniqid();
        mkdir($dir);
        $sha = str_repeat('a', 8).str_repeat('0', 32);
        file_put_contents($dir.'/deploy.log', "\033[1;36m==>\033[0m Running migrations\n  INFO  Running migrations.\n  2026_12_20_100000_create_x ........ 12ms DONE\n  2026_12_20_110000_add_y ........ 4ms DONE\n\033[1;36m==>\033[0m Rebuilding caches\n==> Healthy after 3s, serving aaaaaaaa\nFIRST_CLIENT_SMOKE=PASS\nRESTORE CHECK: PASS (b.sql.gz)\n");
        file_put_contents($dir.'/smoke.log', "SMOKE: PASS\n");

        $run = fn (string $deploy, string $smoke) => $this->sh("bash scripts/ci/deploy-evidence.sh {$sha} {$dir}/{$deploy} {$dir}/{$smoke}", null, ['PATH' => getenv('PATH'), 'GITHUB_STEP_SUMMARY' => $dir.'/summary']);

        [$code] = $run('deploy.log', 'smoke.log');
        $summary = file_get_contents($dir.'/summary');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('| SERVING | aaaaaaaa (matches the commit shipped) |', $summary);
        $this->assertStringContainsString('| SMOKE | PASS |', $summary);
        $this->assertStringContainsString('| FIRST_CLIENT_SMOKE | PASS |', $summary);
        $this->assertStringContainsString('| RESTORE CHECK | PASS |', $summary);
        $this->assertStringContainsString('| MIGRATIONS | 2 DONE |', $summary);
        $this->assertStringContainsString('EVIDENCE: COMPLETE', $summary);

        // A deploy log that printed none of it, and a smoke test that failed.
        unlink($dir.'/summary');
        file_put_contents($dir.'/empty.log', "nothing useful\n");
        file_put_contents($dir.'/smoke-fail.log', "SMOKE: FAIL\n");
        [$code, $out] = $run('empty.log', 'smoke-fail.log');
        $summary = file_get_contents($dir.'/summary');
        $this->assertSame(0, $code, 'It records; the deploy step decides.');
        $this->assertStringContainsString('| SERVING | not reported |', $summary);
        $this->assertStringContainsString('| SMOKE | FAIL |', $summary);
        $this->assertStringContainsString('| FIRST_CLIENT_SMOKE | not reported |', $summary);
        $this->assertStringContainsString('| MIGRATIONS | not reported |', $summary);
        $this->assertStringContainsString('EVIDENCE: INCOMPLETE', $summary);
        $this->assertStringContainsString('::warning', $out);

        File::deleteDirectory($dir);
    }

    public function test_the_browser_suite_runs_as_six_shards_that_together_are_the_whole_suite(): void
    {
        $yaml = File::get($this->root.'/.github/workflows/e2e-tests.yml');

        $this->assertStringContainsString('name: Playwright (${{ matrix.shard }}/6)', $yaml, 'The gate finds the shards by the word Playwright.');
        $this->assertStringContainsString('shard: [1, 2, 3, 4, 5, 6]', $yaml);
        $this->assertStringContainsString('npx playwright test --shard=${{ matrix.shard }}/6', $yaml, 'Every shard runs its own sixth, and no flag drops a project or a spec.');
        $this->assertStringContainsString('fail-fast: false', $yaml);
        $this->assertStringContainsString('name: playwright-report-${{ matrix.shard }}', $yaml, 'Shards must not overwrite each other\'s evidence.');
        $this->assertStringNotContainsString('--grep', $yaml);
        $this->assertStringNotContainsString('--project', $yaml);
    }

    public function test_the_gate_needs_every_playwright_shard_green(): void
    {
        $shards = fn (string ...$states) => array_map(fn ($state, $i) => $this->job('Playwright ('.($i + 1).'/6)', $state), $states, array_keys($states));

        $this->assertSame('green=true', $this->gate([$this->ciRun('completed', 'success')], $shards('success', 'success', 'success', 'success', 'success', 'success'))[0]);

        foreach ([['success', 'success', 'success', 'success', 'success', 'failure'], ['success', 'skipped', 'success', 'success', 'success', 'success'], ['success', 'success', 'success', 'success', 'success', 'cancelled']] as $states) {
            $this->assertSame('green=false', $this->gate([$this->ciRun('completed', 'success')], $shards(...$states))[0], implode(',', $states));
        }
    }

    public function test_the_browser_install_is_bounded_and_retried_so_one_slow_mirror_cannot_set_the_wall_time(): void
    {
        $yaml = File::get($this->root.'/.github/workflows/e2e-tests.yml');

        $this->assertStringContainsString('timeout 240 npx playwright install --with-deps chromium firefox webkit', $yaml);
        $this->assertStringContainsString('for try in 1 2 3', $yaml);
        $this->assertStringContainsString('exit 1', $yaml, 'Three failed tries must still fail the job.');
    }

    public function test_ci_installs_every_browser_the_suite_runs_on_and_keeps_every_project(): void
    {
        $install = File::get($this->root.'/.github/workflows/e2e-tests.yml');
        $config = File::get($this->root.'/frontend/playwright.config.ts');

        $this->assertStringContainsString('playwright install --with-deps chromium firefox webkit', $install);
        $this->assertStringContainsString('include-hidden-files: true', $install, 'The report folders start with a dot: a failed run must leave its evidence.');

        foreach (['chromium', 'laptop', 'firefox', 'webkit', 'mobile-safari', 'mobile-chrome', 'mobile'] as $project) {
            $this->assertStringContainsString("name: '{$project}'", $config);
        }
    }

    /** @return array{0:string,1:string} the one stdout line, and the diagnostics */
    private function gate(array $runs, array $jobs = [], array $annotations = [], int $wait = 0, ?string $branchHead = null): array
    {
        $dir = sys_get_temp_dir().'/ci-gate-'.uniqid();
        mkdir($dir);
        file_put_contents($dir.'/runs.json', json_encode(['workflow_runs' => $runs]));
        file_put_contents($dir.'/jobs.json', json_encode(['jobs' => $jobs]));
        file_put_contents($dir.'/annotations.json', json_encode($annotations));
        file_put_contents($dir.'/head.json', json_encode(['sha' => $branchHead ?? '']));
        // Stands in for GitHub: answers each endpoint from a file, through the real --jq.
        file_put_contents($dir.'/gh', <<<'SH'
        #!/usr/bin/env bash
        url="$2"; expr="$4"; dir="$(dirname "$0")"
        case "$url" in
          *workflows/ci.yml/runs*) file=runs ;;
          */commits/*) file=head ;;
          *check-runs*) file=annotations ;;
          *) file=jobs ;;
        esac
        jq -r "$expr" "$dir/$file.json"
        SH);
        chmod($dir.'/gh', 0755);

        $process = new Process(['bash', 'scripts/ci/ci-is-green.sh', 'abc123', (string) $wait], $this->root, [
            'PATH' => $dir.':'.getenv('PATH'), 'GITHUB_REPOSITORY' => 'o/r', 'CI_GATE_POLL' => '1', 'GITHUB_STEP_SUMMARY' => $dir.'/summary',
        ] + ($branchHead === null ? [] : ['CI_GATE_BRANCH' => 'main']));
        $process->run();
        File::deleteDirectory($dir);

        return [trim($process->getOutput()), $process->getErrorOutput()];
    }

    private function ciRun(string $status, ?string $conclusion, string $event = 'push'): array
    {
        return ['id' => 77, 'status' => $status, 'conclusion' => $conclusion, 'event' => $event];
    }

    private function job(string $name, ?string $conclusion): array
    {
        return ['id' => 5, 'name' => $name, 'status' => $conclusion === null ? 'in_progress' : 'completed', 'conclusion' => $conclusion, 'started_at' => '2026-11-01T10:00:00Z', 'completed_at' => '2026-11-01T10:30:18Z'];
    }

    public function test_only_a_finished_successful_run_of_this_commit_is_green(): void
    {
        $passed = [$this->job('Backend', 'success'), $this->job('Playwright', 'success')];
        $this->assertSame('green=true', $this->gate([$this->ciRun('completed', 'success')], $passed)[0]);
        $this->assertSame('green=true', $this->gate([$this->ciRun('completed', 'success', 'workflow_dispatch')], $passed)[0]);

        foreach (['failure', 'timed_out', 'skipped', 'neutral', 'startup_failure'] as $conclusion) {
            $this->assertSame('green=false', $this->gate([$this->ciRun('completed', $conclusion)])[0], $conclusion);
        }

        // Cancelled is not a failure and not an answer; still going at the deadline, or never started, is waiting.
        $this->assertSame('green=cancelled', $this->gate([$this->ciRun('completed', 'cancelled')])[0]);
        $this->assertSame('green=pending', $this->gate([$this->ciRun('in_progress', null)])[0]);
        $this->assertSame('green=pending', $this->gate([])[0]);
    }

    public function test_a_failed_job_refuses_at_once_while_the_end_to_end_suite_is_still_running(): void
    {
        // Backend failed at minute 10; Playwright runs for hours. Waiting for it cannot make CI green.
        [$answer, $why] = $this->gate([$this->ciRun('in_progress', null)], [$this->job('Backend', 'failure'), $this->job('Playwright', null)]);
        $this->assertSame('green=false', $answer);
        $this->assertStringContainsString('FAILED early', $why);

        // Nothing failed yet, or only a cancelled job: it still waits for CI's own answer.
        $this->assertSame('green=pending', $this->gate([$this->ciRun('in_progress', null)], [$this->job('Backend', 'success'), $this->job('Playwright', null)])[0]);
        $this->assertSame('green=pending', $this->gate([$this->ciRun('in_progress', null)], [$this->job('Backend', 'cancelled')])[0]);
    }

    public function test_a_commit_that_is_no_longer_the_head_of_its_branch_is_superseded_not_red(): void
    {
        // Even a green CI: the newer commit is the one to ship.
        [$answer, $why] = $this->gate([$this->ciRun('completed', 'success')], [], [], 0, 'def456');
        $this->assertSame('green=superseded', $answer);
        $this->assertStringContainsString('Superseded', $why);

        // Still the head: the answer is CI's own.
        $this->assertSame('green=true', $this->gate([$this->ciRun('completed', 'success')], [$this->job('Playwright', 'success')], [], 0, 'abc123')[0]);
        $this->assertSame('green=false', $this->gate([$this->ciRun('completed', 'failure')], [], [], 0, 'abc123')[0]);

        // A lookup that returns nothing never drops a deploy.
        $this->assertSame('green=true', $this->gate([$this->ciRun('completed', 'success')], [$this->job('Playwright', 'success')], [], 0, '')[0]);
    }

    public function test_a_green_run_whose_browser_suite_was_skipped_is_never_a_commit_to_ship(): void
    {
        // Feature pull requests skip Playwright by design and still conclude `success`; a push to main never may.
        foreach ([[], [$this->job('Backend', 'success'), $this->job('Playwright', 'skipped')]] as $jobs) {
            [$answer, $why] = $this->gate([$this->ciRun('completed', 'success')], $jobs);
            $this->assertSame('green=false', $answer);
            $this->assertStringContainsString('Playwright', $why);
        }
    }

    public function test_the_browser_suite_runs_on_develop_main_release_and_manual_runs_and_a_feature_pull_request_says_it_skipped_it(): void
    {
        $ci = File::get($this->root.'/.github/workflows/ci.yml');
        $backend = File::get($this->root.'/.github/workflows/backend-tests.yml');
        $expression = "github.event_name != 'pull_request' || github.base_ref == 'main' || startsWith(github.head_ref, 'release/')";

        // The job condition and the value the summary reports are the same expression, so they cannot drift apart.
        $this->assertStringContainsString("    if: {$expression}\n    uses: ./.github/workflows/e2e-tests.yml", $ci);
        $this->assertStringContainsString("      e2e: \${{ {$expression} }}", $ci);

        // Backend and Frontend are never conditional: every pull request, push and manual run.
        $this->assertSame(0, preg_match('/^  (backend|frontend):\n(?:.*\n)*?    if:/m', preg_replace('/^  e2e:\n(?:.*\n)*/m', '', $ci)));
        $this->assertStringContainsString('push:', $ci);
        $this->assertStringContainsString('branches: [develop, main]', $ci);
        $this->assertStringContainsString('workflow_dispatch:', $ci);

        // No extra runner just to read the other jobs' results: the run's own conclusion is the verdict.
        $this->assertDoesNotMatchRegularExpression('/^  result:/m', $ci);
        $this->assertStringContainsString('intentionally NOT run on this feature pull request', $backend);
    }

    public function test_a_pull_request_on_the_same_commit_is_neither_its_answer_nor_hides_it(): void
    {
        // main syncing back into develop: a green pull request is not a green push.
        $this->assertSame('green=pending', $this->gate([$this->ciRun('completed', 'success', 'pull_request')])[0]);
        $this->assertSame('green=false', $this->gate([$this->ciRun('completed', 'success', 'pull_request'), $this->ciRun('completed', 'failure')])[0]);
        $this->assertSame('green=true', $this->gate([$this->ciRun('in_progress', null, 'pull_request'), $this->ciRun('completed', 'success')], [$this->job('Playwright', 'success')])[0]);
    }

    public function test_a_refusal_names_the_workflow_job_conclusion_time_and_kind(): void
    {
        [$answer, $why] = $this->gate(
            [$this->ciRun('completed', 'failure')],
            [$this->job('Backend', 'success'), $this->job('Playwright', 'cancelled')],
            [['message' => 'The job running on runner has exceeded the maximum execution time of 30 minutes.']],
        );

        $this->assertSame('green=false', $answer, 'Diagnostics stay off stdout: the caller reads one line.');
        $this->assertStringContainsString('workflow "CI", run 77', $why);
        $this->assertStringContainsString('job: Backend | conclusion: success | elapsed: 30m18s | passed', $why);
        $this->assertStringContainsString('job: Playwright | conclusion: cancelled | elapsed: 30m18s | timed out', $why);

        [, $cancelled] = $this->gate([$this->ciRun('completed', 'cancelled')], [$this->job('Playwright', 'cancelled')]);
        $this->assertStringContainsString('conclusion: cancelled | elapsed: 30m18s | cancelled', $cancelled);

        [, $failed] = $this->gate([$this->ciRun('completed', 'failure')], [$this->job('Frontend', 'failure')]);
        $this->assertStringContainsString('conclusion: failure | elapsed: 30m18s | failed', $failed);

        [, $pending] = $this->gate([$this->ciRun('in_progress', null)]);
        $this->assertStringContainsString('(pending)', $pending);
    }

    public function test_the_image_never_receives_env_files_dependencies_tests_or_logs(): void
    {
        $ignored = array_map('trim', file($this->root.'/.dockerignore'));

        foreach (['.env', '**/.env', '**/.env.*', 'backend/vendor', 'backend/tests', 'backend/storage/logs/*', 'frontend/node_modules', 'frontend/dist', 'frontend/e2e', '**/*.log', 'backups'] as $entry) {
            $this->assertContains($entry, $ignored, "{$entry} must stay out of the image");
        }
    }

    // ------------------------------------------------------------ the server's working tree

    /** A server checkout: one commit, an ignored env file and a backups folder. */
    private function serverCheckout(): string
    {
        $dir = sys_get_temp_dir().'/leadflow-guard-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/.gitignore', ".env.*\n/backups\n");
        file_put_contents($dir.'/app.php', "<?php\n");

        foreach (['git init -q -b main', 'git add -A', 'git -c user.email=t@t -c user.name=t commit -qm one'] as $step) {
            $this->sh($step, $dir);
        }
        file_put_contents($dir.'/.env.production', "APP_KEY=secret\n");
        mkdir($dir.'/backups');
        file_put_contents($dir.'/backups/db.sql.gz', 'x');

        return $dir;
    }

    private function guard(string $dir): array
    {
        return $this->sh('. "'.$this->root.'/scripts/lib/worktree-guard.sh" && require_clean_worktree', $dir);
    }

    public function test_a_clean_server_tree_may_deploy_and_env_files_and_backups_do_not_count(): void
    {
        $dir = $this->serverCheckout();
        file_put_contents($dir.'/.last-good-commit', "abc\n");   // written by the last deploy

        [$code, $output] = $this->guard($dir);

        $this->assertSame(0, $code, $output);
        File::deleteDirectory($dir);
    }

    public function test_an_untracked_source_file_on_the_server_aborts_the_deploy(): void
    {
        $dir = $this->serverCheckout();
        file_put_contents($dir.'/hotfix.php', "<?php // edited on the server\n");

        [$code, $output] = $this->guard($dir);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('ABORT DEPLOY', $output);
        $this->assertStringContainsString('hotfix.php', $output);
        File::deleteDirectory($dir);
    }

    public function test_a_modified_source_file_on_the_server_aborts_the_deploy(): void
    {
        $dir = $this->serverCheckout();
        file_put_contents($dir.'/app.php', "<?php // changed by hand\n");

        [$code, $output] = $this->guard($dir);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('app.php', $output);
        File::deleteDirectory($dir);
    }

    public function test_the_production_script_refuses_any_branch_but_main_before_touching_anything(): void
    {
        $dir = $this->serverCheckout();
        mkdir($dir.'/scripts');
        copy($this->root.'/scripts/deploy-production.sh', $dir.'/scripts/deploy-production.sh');
        mkdir($dir.'/scripts/lib');
        copy($this->root.'/scripts/lib/worktree-guard.sh', $dir.'/scripts/lib/worktree-guard.sh');
        $this->sh('git add -A && git -c user.email=t@t -c user.name=t commit -qm scripts', $dir);

        [$code, $output] = $this->sh('bash scripts/deploy-production.sh', $dir, ['PRODUCTION_PATH' => $dir, 'DEPLOY_BRANCH' => 'develop', 'PATH' => getenv('PATH')]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('production deploys only from main', $output);
        $this->assertStringNotContainsString('docker', strtolower($output), 'nothing was built or started');
        File::deleteDirectory($dir);
    }

    public function test_a_stacked_pull_request_gets_checks_and_the_browser_suite_runs_on_a_production_build(): void
    {
        $ci = File::get($this->root.'/.github/workflows/ci.yml');
        $e2e = File::get($this->root.'/.github/workflows/e2e-tests.yml');
        $affected = File::get($this->root.'/.github/workflows/e2e-affected.yml');

        // The pull_request trigger names no base branch, so a pull request into a feature branch is checked too.
        $this->assertMatchesRegularExpression('/^  pull_request:\n(?!    branches)/m', $ci);

        // Every shard drives the built app, not the dev server, and still runs the whole suite.
        $this->assertStringContainsString('npx vite build', $e2e);
        $this->assertStringContainsString('npx vite preview', $e2e);
        $this->assertStringNotContainsString('npm run dev', $e2e);

        // The affected-spec job never carries the word the production gate counts, and never replaces a shard.
        $this->assertStringContainsString('name: Affected browser specs', $affected);
        $this->assertStringNotContainsString('name: Playwright', $affected);
        $this->assertStringContainsString("github.base_ref != 'main' && !startsWith(github.head_ref, 'release/')", $ci);
    }

    public function test_the_affected_spec_picker_catches_the_paths_that_guard_isolation_and_permissions(): void
    {
        $pick = fn (string $changed) => trim((string) shell_exec('cd '.escapeshellarg($this->root).' && PICK_CHANGED='.escapeshellarg($changed).' scripts/ci/pick-affected-specs.sh develop HEAD'));

        foreach (['backend/routes/api.php', 'backend/app/Policies/LeadPolicy.php', 'backend/app/Http/Middleware/HideRestrictedFields.php', 'backend/app/Models/Concerns/BelongsToTenant.php', 'backend/app/Models/Scopes/TenantScope.php', 'backend/app/Support/TenantContext.php', 'backend/app/Http/Controllers/Api/V1/LeadController.php', 'frontend/src/features/leads/LeadPage.tsx'] as $path) {
            $picked = $pick($path);
            $this->assertStringContainsString('e2e/specs/tenant-isolation.spec.ts', $picked, $path);
            $this->assertStringContainsString('e2e/specs/role-tabs.spec.ts', $picked, $path);
        }

        // A change that guards nothing picks nothing, and a changed spec picks itself.
        $this->assertSame('', $pick('docs/redesign/PROGRESS.md'));
        $this->assertSame('e2e/specs/role-tabs.spec.ts', $pick('frontend/e2e/specs/role-tabs.spec.ts'));
    }
}
