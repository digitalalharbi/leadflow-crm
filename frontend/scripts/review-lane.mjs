#!/usr/bin/env node
// Acceptance review of one lane branch against the radical-redesign spec (sections 2-6, 8). Read-only: it never edits a branch.
//   node scripts/review-lane.mjs origin/feat/radical2-admin-1 [--pr 588]
// It reports facts a reviewer needs and flags what fails the bar; it cannot judge whether a layout is beautiful, only whether the
// evidence the spec demands exists (before/after, tests, shared components, i18n integrity, no native select, no fork).
import { execFileSync } from 'node:child_process'
import { findDuplicateKeys } from './lib/i18nDuplicates.mjs'

let branch = process.argv[2]
if (!branch) { console.error('usage: review-lane.mjs <ref|--pr N> [--pr N]'); process.exit(2) }
const pr = process.argv.includes('--pr') ? process.argv[process.argv.indexOf('--pr') + 1] : null
const git = (...a) => execFileSync('git', a, { encoding: 'utf8', maxBuffer: 1 << 28 })
// A merged PR is reviewed as its own change: first parent of the merge commit against the PR head.
let base
if (pr && (branch === '--pr' || branch === 'merged')) {
  const info = JSON.parse(execFileSync('gh', ['api', `repos/digitalalharbi/leadflow-crm/pulls/${pr}`, '--jq', '{m:.merge_commit_sha,h:.head.sha,b:.base.sha}'], { encoding: 'utf8' }))
  try { git('cat-file', '-e', info.h) } catch { execFileSync('git', ['fetch', '-q', 'origin', `pull/${pr}/head`]) }
  branch = info.h
  base = git('merge-base', info.b, info.h).trim()
} else base = git('merge-base', 'origin/develop', branch).trim()
const files = git('diff', '--name-status', `${base}...${branch}`).trim().split('\n').filter(Boolean).map((l) => { const [st, ...p] = l.split('\t'); return { st: st[0], path: p[p.length - 1] } })
const stat = Object.fromEntries(git('diff', '--numstat', `${base}...${branch}`).trim().split('\n').filter(Boolean).map((l) => { const [a, d, p] = l.split('\t'); return [p.split(' => ').pop(), { add: +a || 0, del: +d || 0 }] }))
const diff = git('diff', '-U0', `${base}...${branch}`, '--', 'frontend/src', 'backend/app', ':!*.test.ts', ':!*.test.tsx', ':!*.spec.ts')

const isTest = (p) => /\.(test|spec)\.tsx?$|backend\/tests\//.test(p)
const src = files.filter((f) => /^frontend\/src\//.test(f.path) && !isTest(f.path) && !/i18n\//.test(f.path))
const pages = src.filter((f) => /\/pages\/|\/components\//.test(f.path))
const tests = files.filter((f) => isTest(f.path))
const shots = files.filter((f) => /^docs\/redesign\/.+\.(png|jpe?g|webp)$/.test(f.path))
const before = shots.filter((f) => /before/i.test(f.path)); const after = shots.filter((f) => /after/i.test(f.path))
const added = files.filter((f) => f.st === 'A')

const flags = []
const note = (level, text) => flags.push(`${level} ${text}`)

// Evidence: before/after screenshots
if (!shots.length) note('FAIL', 'no before/after screenshots under docs/redesign/<lane>/ (spec 8.1: evidence is the picture, not the claim)')
else if (!before.length || !after.length) note('FAIL', `screenshots are one-sided: ${before.length} before, ${after.length} after`)
else if (Math.abs(before.length - after.length) > 1) note('WARN', `before/after counts differ: ${before.length}/${after.length}`)

// Tests
const frontendTests = tests.filter((f) => /frontend/.test(f.path)); const backendTests = tests.filter((f) => /backend/.test(f.path))
if (pages.length && !frontendTests.length) note('FAIL', 'screens changed but no test file added or touched in the same slice')
for (const f of added.filter((a) => /^frontend\/src\/(pages|components)\/.+\.tsx$/.test(a.path) && !isTest(a.path))) {
  const stem = f.path.replace(/\.tsx$/, '')
  if (!tests.some((t) => t.path.startsWith(stem + '.') || t.path.includes(stem.split('/').pop() + '.test'))) note('WARN', `new component without its own test: ${f.path}`)
}

// Forks of the shared kit: new components that look like cards/pills/chips/sheets outside components/ui
const KIT = /(Card|Pill|Chip|Mark|Sheet|Ribbon|Board|Badge|Drawer|EmptyState|Tabs|Kpi|Metric)\b/
const forks = added.filter((a) => /^frontend\/src\/components\/(?!ui\/)/.test(a.path) && !isTest(a.path) && KIT.test(a.path.split('/').pop().replace('.tsx', '')))
const exportsFork = []
for (const f of forks) {
  const text = git('show', `${branch}:${f.path}`)
  for (const m of text.matchAll(/export (?:function|const) ([A-Z]\w*(?:Card|Pill|Chip|Mark|Sheet|Ribbon|Badge)\w*)/g)) exportsFork.push(`${f.path}: ${m[1]}`)
}
if (exportsFork.length) note('WARN', `possible fork of the shared kit (BoardCard/MetricPill/StatusMark/PlatformChips/Sheet/EmptyState in components/ui): ${exportsFork.join('; ')}`)

// Native select, raw hard-coded styles
const addedLines = diff.split('\n').filter((l) => l.startsWith('+') && !l.startsWith('+++'))
const sel = addedLines.filter((l) => /<select[\s>]|<Select[\s>]|<datalist/.test(l))
if (sel.length) note('FAIL', `${sel.length} added native select/datalist line(s)`)
const hex = addedLines.filter((l) => /#[0-9a-fA-F]{6}\b/.test(l) && !/^\+\s*(\/\/|\*)/.test(l))
if (hex.length > 3) note('WARN', `${hex.length} hand-written hex colours in added lines (platform colours must come from the provider registry / tokens)`)
const zeros = addedLines.filter((l) => /\?\? 0\b|\|\| 0\b/.test(l) && /(count|total|rate|spend|cost|revenue)/i.test(l))
if (zeros.length) note('WARN', `${zeros.length} added "?? 0" on a KPI-looking value (absent data must be "—", never 0)`)
const colleagues = addedLines.filter((l) => /(محمد الحربي|Mohammed Al-?Harbi|عبدالله الحيسوني|رنا سندي|تميم الخراشي|محسن الخبش)/.test(l))
if (colleagues.length) note('FAIL', 'a real person name appears in added lines (no real colleague names in samples)')

// i18n integrity of both language files on the branch
for (const lang of ['ar', 'en']) {
  try {
    const dups = findDuplicateKeys(git('show', `${branch}:frontend/src/i18n/${lang}.ts`), `${lang}.ts`)
    if (dups.length) note('FAIL', `i18n duplicate key: ${dups.slice(0, 3).join(' | ')}`)
  } catch { /* file not on the branch */ }
}

// Routes: paths added or removed in App.tsx
const routeAdds = addedLines.filter((l) => /<Route|path=|'\/[a-z-]+(\/:[a-z]+)?'/.test(l) && /path|Route/.test(l))
// Substance: a rebuild changes structure. Net lines and deletions per touched screen file.
const touched = pages.map((f) => ({ ...f, ...(stat[f.path] ?? { add: 0, del: 0 }) }))
const decorative = touched.filter((f) => f.st === 'M' && f.add + f.del <= 12)
if (touched.length && decorative.length / touched.length > 0.6) note('WARN', `${decorative.length} of ${touched.length} touched screen files changed by <= 12 lines: reads as decoration, not a rebuild`)
const classOnly = (() => { let c = 0, t = 0; for (const l of addedLines) { t++; if (/className=|cn\(|class:/.test(l) && !/(t\(|=>|useQuery|onClick|function )/.test(l)) c++ } return t ? c / t : 0 })()
if (classOnly > 0.45 && addedLines.length > 40) note('WARN', `${Math.round(classOnly * 100)}% of added lines are class-name only`)
const backend = files.filter((f) => /^backend\//.test(f.path) && !isTest(f.path))
const isolation = tests.some((t) => /Isolation|Tenant|CrossTenant/i.test(t.path)) || /Isolation|tenant/i.test(addedLines.join('\n').slice(0, 1e6))
if (backend.length && !backendTests.length) note('FAIL', `${backend.length} backend file(s) changed with no backend test`)
if (backend.length && !isolation) note('WARN', 'backend touched: no test named for tenant isolation among the changed tests')

let body = ''
if (pr) {
  try { body = execFileSync('gh', ['api', `repos/digitalalharbi/leadflow-crm/pulls/${pr}`, '--jq', '.body'], { encoding: 'utf8' }) } catch { note('WARN', 'could not read the PR body') }
  if (body) {
    if (/LIVE_VERIFIED|deployed/i.test(body.replace(/never (written )?LIVE_VERIFIED|not (verified )?live|not deployed|never "deployed"/gi, ''))) note('WARN', 'PR body uses LIVE_VERIFIED/deployed wording: check it carries external evidence')
    if (!/tenant|isolation|عزل|backend untouched|Backend untouched/i.test(body)) note('FAIL', 'PR body names no tenant-isolation test and does not say the backend is untouched')
    if (!/before|قبل/i.test(body) || !/after|بعد/i.test(body)) note('WARN', 'PR body has no before/after section')
    if (!/IMPLEMENTED_NOT_VERIFIED|VERIFIED|AWAITING|BLOCKED/.test(body)) note('WARN', 'PR body has no status word from the vocabulary')
  }
}

console.log(`# ${branch}${pr ? ` (PR #${pr})` : ''} vs develop ${base.slice(0, 8)}`)
console.log(`files ${files.length} (added ${added.length}) · screens/components ${pages.length} · tests ${tests.length} (frontend ${frontendTests.length}, backend ${backendTests.length}) · screenshots ${before.length} before / ${after.length} after`)
console.log(`lines +${Object.values(stat).reduce((a, s) => a + s.add, 0)} -${Object.values(stat).reduce((a, s) => a + s.del, 0)} · route-ish added lines ${routeAdds.length}`)
console.log(flags.length ? flags.join('\n') : 'no flags')
process.exit(flags.some((f) => f.startsWith('FAIL')) ? 1 : 0)
