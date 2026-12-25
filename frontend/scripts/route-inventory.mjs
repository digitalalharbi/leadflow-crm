#!/usr/bin/env node
// Route + tab inventory from the real router, and the single delivery matrix (docs/redesign/MATRIX.md).
//   node scripts/route-inventory.mjs --json      print the inventory
//   node scripts/route-inventory.mjs --write     regenerate docs/redesign/MATRIX.md (keeps the hand-written evidence)
//   node scripts/route-inventory.mjs --check     fail when the matrix is stale or an evidence row names no route
// Hand-written facts live in docs/redesign/matrix-evidence.json, keyed by "<route>" or "<route>#<tab>". The script never
// invents evidence: a row with none says so, and its status stays OPEN.
import { readFileSync, writeFileSync, existsSync, mkdirSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { inventory, root } from './lib/routerInventory.mjs'

const docs = join(root, '..', 'docs', 'redesign')
const matrixFile = join(docs, 'MATRIX.md')
const evidenceFile = join(docs, 'matrix-evidence.json')

/** Components that are the shared kit: a row that imports none of them is a page still on its own styling. */
export const SHARED_KIT = [
  'BoardCard', 'BoardGrid', 'PlatformChips', 'MetricPill', 'StatusMark', 'Sheet', 'EmptyState', 'OptionChips', 'FilterChips', 'Tabs', 'StatCard',
  'KpiCard', 'MetricCard', 'AreaTrend', 'PipelineFunnel', 'ComparisonCard', 'ProviderMark', 'DateRangeBar', 'ChoiceSelect', 'OptionPicker', 'Drawer', 'ConnectionState',
]
const prsFile = join(docs, 'prs.json')
/** The shared library of the redesign (components/ui, owned by M1) against the cards it replaces. Counted as JSX uses in the files a page reaches. */
export const ADOPT = ['BoardCard', 'BoardGrid', 'PlatformChips', 'MetricPill', 'StatusMark', 'Sheet']
export const LEGACY = ['KpiCard', 'ChartCard', 'StatCard', 'MetricCard']
const REQUIRED = ['pr', 'beforeAfter', 'interaction', 'viewports', 'ci', 'gaps']

const LIVE = '—'

export function build() {
  const { rows, orphans } = inventory()
  const evidence = existsSync(evidenceFile) ? JSON.parse(readFileSync(evidenceFile, 'utf8')) : {}
  const out = []
  for (const r of rows) {
    const names = new Set()
    for (const f of r.reach) {
      const text = readFileSync(join(root, f), 'utf8')
      for (const n of SHARED_KIT) if (new RegExp(`\\b${n}\\b`).test(text) && !f.endsWith(`/${n}.tsx`)) names.add(n)
    }
    const uses = (names) => Object.fromEntries(names.map((n) => [n, r.reach.reduce((a, f) => a + (readFileSync(join(root, f), 'utf8').match(new RegExp(`<${n}[\\s>/]`, 'g')) ?? []).length, 0)]).filter(([, c]) => c > 0))
    const adopted = uses(ADOPT)
    const legacy = uses(LEGACY)
    const adoption = !Object.keys(adopted).length ? (Object.keys(legacy).length ? 'LEGACY' : 'NONE') : Object.keys(legacy).length ? 'MIXED' : 'ADOPTED'
    const role = r.group === 'public' ? 'عام' : r.group === 'platform' ? 'مالك المنصة' : r.permissions.length ? [...new Set(r.permissions)].join(' | ') : 'أي مستخدم مسجّل'
    const base = { id: r.path, route: r.path, group: r.group, role, shared: [...names].sort(), adopted, legacy, adoption, page: r.components.join(' + ') || (r.redirectTo ? `→ ${r.redirectTo}` : '—'), features: r.features }
    out.push(base)
    const seen = new Set()
    for (const t of r.tabs) for (const key of t.keys) {
      if (seen.has(key)) continue
      seen.add(key)
      out.push({ ...base, id: `${r.path}#${key}`, tab: key, tabSource: t.source, tabDecl: t.name })
    }
  }
  // PR + SHA column: which pull requests of the redesign round changed a file this page reaches (docs/redesign/prs.json, from `--prs`).
  const prs = existsSync(prsFile) ? JSON.parse(readFileSync(prsFile, 'utf8')) : []
  const reachOf = new Map(rows.map((r) => [r.path, new Set(r.reach)]))
  for (const row of out) {
    const reach = reachOf.get(row.route) ?? new Set()
    row.prs = prs.filter((p) => p.files.some((f) => reach.has(f))).map((p) => `#${p.number}@${p.sha.slice(0, 7)} ${p.state}`)
  }
  for (const row of out) {
    const e = { ...(evidence[row.id] ?? {}) }
    if (!e.pr && row.prs.length) e.pr = row.prs.join(', ')
    row.evidence = e
    const missing = REQUIRED.filter((k) => !e[k] || (Array.isArray(e[k]) && !e[k].length))
    row.status = !Object.keys(evidence[row.id] ?? {}).length ? 'NO_EVIDENCE' : missing.length ? 'OPEN' : e.live ? 'LIVE_VERIFIED' : 'IMPLEMENTED_NOT_VERIFIED'
    row.missing = missing
  }
  return { rows: out, orphans, evidence }
}

const cell = (v) => (v == null || v === '' ? '—' : String(v).replace(/\|/g, '\\|').replace(/\n/g, ' '))

export function render({ rows, orphans }) {
  const pages = rows.filter((r) => !r.tab && r.group !== 'public')
  const adoption = pages.reduce((a, r) => ((a[r.adoption] = (a[r.adoption] ?? 0) + 1), a), {})
  const counts = rows.reduce((a, r) => ((a[r.status] = (a[r.status] ?? 0) + 1), a), {})
  const head = `# مصفوفة التسليم — صفحة / تبويب (M10)

> مولَّدة من \`App.tsx\` ومن تصريحات التبويبات في الصفحات عبر \`npm run matrix\` (frontend/scripts/route-inventory.mjs). لا تُحرَّر يدويًا:
> الأدلة (PR, قبل/بعد, اختبار, CI, نشر حي, نواقص) تُضاف في \`docs/redesign/matrix-evidence.json\` بمفتاح الصفّ، ثم تُعاد التوليد.
> الحالة: \`NO_EVIDENCE\` لا شيء مسجَّل · \`OPEN\` أدلة ناقصة · \`IMPLEMENTED_NOT_VERIFIED\` أدلة محلية كاملة بلا تحقق حي · \`LIVE_VERIFIED\` يتطلب حقل \`live\` بدليل خارجي فقط.

الصفوف: ${rows.length} (${Object.entries(counts).map(([k, v]) => `${k}: ${v}`).join(' · ')}). اعتماد مكتبة التصميم المشتركة في صفحات التطبيق (${pages.length}): ${Object.entries(adoption).map(([k, v]) => `${k}: ${v}`).join(' · ')} — ADOPTED تستعمل المكتبة فقط، MIXED مع بطاقات قديمة، LEGACY قديمة فقط، NONE لا هذا ولا ذاك. صفحات يتيمة (ملف صفحة لا يصل إليه أي مسار): ${orphans.length ? orphans.join(', ') : 'لا شيء'}.

| الصفحة/المسار | الدور | PR + SHA | رابط قبل/بعد | مكونات مشتركة | اعتماد مكتبة التصميم | تجربة تفاعل | مقاس/لغة/وضع | حالة CI | دليل نشر حي | نواقص | الحالة |
|---|---|---|---|---|---|---|---|---|---|---|---|
`
  const lines = rows.map((r) => {
    const e = r.evidence
    const name = r.tab ? `\`${r.route}\` ▸ تبويب \`${r.tab}\`` : `\`${r.route}\` (${r.page})`
    const gaps = [e.gaps, r.missing.length && r.status !== 'NO_EVIDENCE' ? `ينقص: ${r.missing.join(', ')}` : ''].filter(Boolean).join(' · ')
    return `| ${[name, r.role, e.pr, e.beforeAfter, r.tab ? '↑ صفحة المسار' : r.shared.length ? r.shared.join(', ') : 'لا مكوّن مشترك', r.tab ? '↑' : `${r.adoption}${Object.keys(r.adopted).length ? ' ' + Object.entries(r.adopted).map(([k, v]) => `${k}×${v}`).join(' ') : ''}${Object.keys(r.legacy).length ? ' · قديم: ' + Object.entries(r.legacy).map(([k, v]) => `${k}×${v}`).join(' ') : ''}`, e.interaction, e.viewports, e.ci, e.live ?? LIVE, gaps || (r.status === 'NO_EVIDENCE' ? 'لا دليل مسجَّل' : ''), r.status].map(cell).join(' | ')} |`
  })
  return head + lines.join('\n') + '\n'
}

if (process.argv[1] && process.argv[1].endsWith('route-inventory.mjs')) {
  const arg = process.argv[2] ?? '--json'
  if (arg === '--prs') {
    // Collects the redesign round's pull requests (number >= FROM, default 586) with the frontend files each changed.
    const { execFileSync } = await import('node:child_process')
    const from = Number(process.argv[3] ?? 586)
    const gh = (...a) => JSON.parse(execFileSync('gh', ['api', ...a], { encoding: 'utf8', maxBuffer: 1 << 28 }))
    const list = [...gh('repos/digitalalharbi/leadflow-crm/pulls?state=all&per_page=100&sort=created&direction=desc')].filter((p) => p.number >= from && !/^release\//.test(p.head.ref))
    const out = []
    for (const p of list) {
      const files = gh(`repos/digitalalharbi/leadflow-crm/pulls/${p.number}/files?per_page=100`).map((f) => f.filename.replace(/^frontend\//, ''))
      out.push({ number: p.number, title: p.title, sha: p.head.sha, state: p.merged_at ? 'merged' : p.state, files })
    }
    mkdirSync(docs, { recursive: true })
    writeFileSync(prsFile, JSON.stringify(out.sort((a, b) => a.number - b.number), null, 1) + '\n')
    console.log(`${out.length} pull requests recorded`)
    process.exit(0)
  }
  const data = build()
  if (arg === '--json') console.log(JSON.stringify(data.rows.map((r) => ({ ...r, evidence: undefined })), null, 1))
  else if (arg === '--write') {
    mkdirSync(docs, { recursive: true })
    if (!existsSync(evidenceFile)) writeFileSync(evidenceFile, '{}\n')
    writeFileSync(matrixFile, render(data))
    console.log(`matrix written: ${data.rows.length} rows`)
  } else if (arg === '--check' || arg === '--parity') {
    const strict = arg === '--check'
    const problems = []
    const ids = new Set(data.rows.map((r) => r.id))
    for (const k of strict ? Object.keys(data.evidence) : []) if (!ids.has(k)) problems.push(`matrix-evidence.json names "${k}", which is not a route or tab of the router`)
    for (const [k, e] of strict ? Object.entries(data.evidence) : []) if (e.live && !/^https?:|^run \d+|^sha [0-9a-f]{7,}/i.test(e.live)) problems.push(`"${k}" claims live proof without an external reference (url, run id or sha)`)
    if (data.orphans.length) problems.push(`page files no route reaches: ${data.orphans.join(', ')}`)
    // The design sweep's own list (src/test/routeInventory.ts, when the design lane has landed it) must name every route of the router.
    const sweepList = join(root, 'src', 'test', 'routeInventory.ts')
    if (strict && existsSync(sweepList)) {
      const listed = new Set([...readFileSync(sweepList, 'utf8').matchAll(/['"](\/[^'"]*|\*)['"]/g)].map((m) => m[1]))
      const routes = [...new Set(data.rows.filter((r) => !r.tab).map((r) => r.route))]
      for (const r of routes) if (!listed.has(r)) problems.push(`route ${r} is in the router but in no list of src/test/routeInventory.ts`)
    }
    const current = existsSync(matrixFile) ? readFileSync(matrixFile, 'utf8') : ''
    if (strict && current !== render(data)) problems.push('docs/redesign/MATRIX.md is stale: run `npm run matrix`')
    if (problems.length) { console.error('route matrix check failed:\n  ' + problems.join('\n  ')); process.exit(1) }
    console.log(`route ${strict ? 'matrix' : 'parity'} ok (${data.rows.length} rows)`)
  }
}
