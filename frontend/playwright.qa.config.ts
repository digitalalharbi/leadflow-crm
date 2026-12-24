import { defineConfig, devices } from '@playwright/test'
import { existsSync, readdirSync } from 'node:fs'

/**
 * M10 visual sweep: one project per engine and device class, the matrix itself (widths x themes x locales x roles x states)
 * lives in the spec and is chosen by environment, so a smoke run is cheap and QA_FULL=1 is the whole eight-width matrix.
 *
 *   flock /tmp/heavy.lock npx playwright test -c playwright.qa.config.ts                 # smoke: chromium, 390+1440, ar, light, admin
 *   QA_FULL=1 QA_ROLES=admin,manager,rep1,finance,marketing,client,broker,owner,anonymous,isolation flock /tmp/heavy.lock npx playwright test -c playwright.qa.config.ts
 *
 * WebKit and Firefox run only where their browsers are installed (`npx playwright install webkit`); a machine without them
 * reports "webkit: not installable here" in the summary instead of silently dropping it.
 */
const BASE_URL = process.env.E2E_BASE_URL ?? 'http://127.0.0.1:5173'
const browsersDir = process.env.PLAYWRIGHT_BROWSERS_PATH ?? `${process.env.HOME}/.cache/ms-playwright`
const installed = (name: string) => existsSync(browsersDir) && readdirSync(browsersDir).some((d) => d.startsWith(name))

const engines = [
  { name: 'chromium', use: { ...devices['Desktop Chrome'] }, on: true },
  { name: 'webkit', use: { ...devices['Desktop Safari'] }, on: installed('webkit') || Boolean(process.env.QA_WEBKIT) },
  { name: 'firefox', use: { ...devices['Desktop Firefox'] }, on: installed('firefox') || Boolean(process.env.QA_FIREFOX) },
]

export default defineConfig({
  testDir: './e2e/qa',
  outputDir: './e2e/.results-qa',
  globalSetup: './e2e/global-setup.ts',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  timeout: 25 * 60_000,
  expect: { timeout: 10_000 },
  reporter: [['list']],
  use: { baseURL: BASE_URL, trace: 'off', screenshot: 'off', actionTimeout: 10_000, navigationTimeout: 25_000, locale: 'ar-SA' },
  projects: engines.filter((e) => e.on).map(({ name, use }) => ({ name, use })),
  webServer: process.env.E2E_NO_SERVER ? undefined : { command: 'npm run dev -- --port 5173 --host 127.0.0.1', url: BASE_URL, reuseExistingServer: true, timeout: 60_000 },
})
