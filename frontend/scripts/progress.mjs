#!/usr/bin/env node
// docs/redesign/PROGRESS.md — the central execution matrix for lanes M1-M10, computed from evidence, never estimated.
//   node scripts/progress.mjs --write     regenerate PROGRESS.md from MATRIX evidence + pr-state.json
//   node scripts/progress.mjs --check     fail when PROGRESS.md is stale
//   node scripts/progress.mjs --refresh   re-read PR states and the production sha with `gh` and git, write pr-state.json
// A criterion counts only with proof the script can see: a file on disk, a merged PR in the snapshot, a production sha,
// an external live reference. Prose in matrix-evidence.json is never enough by itself.
import { execFileSync } from 'node:child_process'
import { existsSync, readdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { build } from './route-inventory.mjs'

const root = join(dirname(fileURLToPath(import.meta.url)), '..')
const repo = join(root, '..')
const docs = join(repo, 'docs/redesign')
const stateFile = join(docs, 'pr-state.json')
const out = join(docs, 'PROGRESS.md')
const REPO = 'digitalalharbi/leadflow-crm'

export const LANES = {
  M1: { name: 'نظام التصميم والهيكل والصفحات العامة', target: 'مكتبة مشتركة معتمدة فعليًا، هيكل وتنقل وجوال، هوية موحدة للصفحات العامة', test: (id) => /^\/(login|invite|i\/|set-password|forgot-password|verify-email|reset-password|accept-invite|welcome|features|journey|vision|privacy|terms|data-deletion|security|insights|pricing|signup|contact|about|dev)/.test(id) || id === '/' },
  M2: { name: 'لوحة المالك والمؤسسات والصلاحيات', target: 'لوحة تشغيل منصة، باقات وخدمات وتكاملات وإشراف، عزل بين المستأجرين', test: (id) => /^\/(platform|audit|access|readiness)/.test(id) },
  M3: { name: 'مركز التكاملات والمزامنة', target: 'مركز توصيل مع OAuth وصحة مزامنة وإسناد وجودة بيانات', test: (id) => /^\/(integrations|connect|data-quality)/.test(id) },
  M4: { name: 'الرئيسية والمشاريع والحملات', target: 'مركز قيادة، شبكة مشاريع، حملات وإبداعات بمقاييس حقيقية', test: (id) => /^\/(dashboard|projects|companies|partners|campaigns|creatives)/.test(id) },
  M5: { name: 'العملاء واليومي والمبيعات والزيارات', target: 'قائمة عملاء وبطاقة تفاصيل بخطوة تالية، يومي ومهام، Kanban وزيارات', test: (id) => /^\/(leads|pipeline|my-day|work|tasks|follow-ups|visits)/.test(id) },
  M6: { name: 'البريد وواتساب والوارد والإشعارات', target: 'مركز تواصل موحد: وارد، بريد، واتساب، قوالب، إشعارات وتسليم حقيقي', test: (id) => /^\/(inbox|emails|notifications)/.test(id) },
  M7: { name: 'الروابط والنماذج وصفحات الهبوط', target: 'مركز روابط، محرر نماذج وصفحات بإصدارات، قمع من النقرة إلى النتيجة', test: (id) => /^\/(tracking|l\/|p\/)/.test(id) },
  M8: { name: 'التقارير والتحليلات والروابط الحية', target: 'نظام تقرير واحد لكل الأسطح، رابط عام، تصدير ونسخ محفوظة', test: (id) => /^\/(reports|r\/)/.test(id) },
  M9: { name: 'الأتمتة والوكلاء والإعدادات والفريق', target: 'مصمم خطوات، سجل تنفيذ، وكلاء موثقون، إعدادات ومصفوفة صلاحيات', test: (id) => /^\/(automation|agents|settings|users)/.test(id) },
}
const CRITERIA = [
  ['merged', 'كل PR مذكور مدموج في develop (لقطة PR)'],
  ['beforeAfter', 'لقطات قبل/بعد موجودة فعلًا في المستودع'],
  ['interaction', 'ملف اختبار التفاعل المذكور موجود'],
  ['ci', 'دليل CI مسجّل (رقم تشغيل أو أخضر)'],
  ['production', 'وصل الإنتاج (commit الدمج ضمن sha النشر)'],
  ['compact', 'التصميم المدمج: قياس حارس الكثافة ضمن الميزانية على 1440 و390 (أو مسجَّل مُعاد بناؤه)'],
  ['live', 'مُتحقَّق منه بالعين على الإنتاج (مرجع خارجي)'],
]

const sh = (cmd, args) => execFileSync(cmd, args, { cwd: repo, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim()
const walk = (dir, acc = []) => { for (const d of readdirSync(dir, { withFileTypes: true })) { if (d.name === 'node_modules' || d.name.startsWith('.')) continue; const p = join(dir, d.name); d.isDirectory() ? walk(p, acc) : acc.push(p) } return acc }

function prNumbers(text) {
  return [...new Set([...(text ?? '').matchAll(/#(\d{3,4})\b/g)].map((m) => m[1]))]
}

function refresh() {
  const { rows } = build()
  const nums = new Set()
  for (const r of rows) for (const n of prNumbers(r.evidence.pr)) nums.add(n)
  for (const d of readJson('dimensions.json', { dimensions: [] }).dimensions) for (const f of d.functions) for (const c of f.criteria) for (const e of c.evidence) if (e.pr) nums.add(String(e.pr))
  const run = JSON.parse(sh('gh', ['api', `repos/${REPO}/actions/workflows/deploy-production.yml/runs?status=success&per_page=1`])).workflow_runs[0]
  const production = { sha: run.head_sha, run: run.id, at: run.updated_at }
  const prs = {}
  for (const n of [...nums].sort()) {
    try {
      const p = JSON.parse(sh('gh', ['api', `repos/${REPO}/pulls/${n}`]))
      let inProduction = false
      if (p.merged && p.merge_commit_sha) { try { sh('git', ['merge-base', '--is-ancestor', p.merge_commit_sha, production.sha]); inProduction = true } catch { inProduction = false } }
      prs[n] = { title: p.title, state: p.merged ? 'merged' : p.state, base: p.base.ref, mergeSha: p.merge_commit_sha?.slice(0, 8) ?? null, inProduction }
    } catch { prs[n] = { state: 'unknown' } }
  }
  writeFileSync(stateFile, JSON.stringify({ production, prs }, null, 1) + '\n')
  console.log(`pr-state.json: ${Object.keys(prs).length} PRs, production ${production.sha.slice(0, 8)} (run ${production.run})`)
}

/** The eleven dimensions of the owner's completion standard (docs/redesign/dimensions.json). A criterion counts only when ALL its evidence resolves. */
export function dimensions(state) {
  const spec = readJson('dimensions.json', { dimensions: [] })
  const live = readJson('live-evidence.json', {})
  const ok = (ev) => {
    if (ev.file) {
      const f = join(repo, ev.file)
      if (!existsSync(f)) return false
      return ev.grep ? new RegExp(ev.grep).test(readFileSync(f, 'utf8')) : true
    }
    if (ev.pr) return state.prs?.[ev.pr]?.state === 'merged'
    if (ev.production) return Boolean(state.production?.sha)
    if (ev.live) return /^https?:|^run \d+|^sha [0-9a-f]{7,}/i.test(live[ev.live] ?? '')
    if (ev.deployLog) return state.production?.[ev.deployLog] === true
    return false
  }
  return spec.dimensions.map((d) => {
    const functions = d.functions.map((f) => ({ name: f.name, criteria: f.criteria.map((c) => ({ ...c, met: c.evidence.every(ok), missing: c.evidence.filter((e) => !ok(e)) })) }))
    const all = functions.flatMap((f) => f.criteria)
    return { id: d.id, name: d.name, functions, met: all.filter((c) => c.met).length, total: all.length }
  })
}

export function compute() {
  const { rows } = build()
  const state = existsSync(stateFile) ? JSON.parse(readFileSync(stateFile, 'utf8')) : { production: null, prs: {} }
  const files = walk(repo).map((f) => f.slice(repo.length + 1))
  const base = new Set(files.map((f) => f.split('/').pop()))
  const compactBaseline = readJson('compact-baseline.json', {})
  const compactRebuilt = readJson('compact-rebuilt.json', [])
  const has = (re) => files.some((f) => re.test(f))
  const proofs = (row) => {
    const e = row.evidence
    const nums = prNumbers(e.pr)
    const sts = nums.map((n) => state.prs[n])
    const ba = [...(e.beforeAfter ?? '').matchAll(/docs\/redesign\/[^\s,،()]+?\.(?:png|jpe?g)/g)].map((m) => m[0])
    const baOk = ba.some((p) => (p.includes('*') ? has(new RegExp('^' + p.replace(/[.+?^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*') + '$')) : files.includes(p)))
    const tests = [...(e.interaction ?? '').matchAll(/[A-Za-z0-9_.-]+\.(?:test|spec)\.tsx?/g)].map((m) => m[0])
    const ci = e.ci && !/لم يُشغَّل|لم تُشغَّل/.test(e.ci) && /أخضر|green|success|نجح|\d{8,}/i.test(e.ci)
    const merged = nums.length > 0 && sts.every((s) => s?.state === 'merged')
    return {
      merged,
      beforeAfter: baOk,
      interaction: tests.some((t) => base.has(t)),
      ci: Boolean(ci),
      production: merged && sts.every((s) => s.inProduction),
      compact: compactOf(row.route, compactBaseline, compactRebuilt),
      live: Boolean(e.live && /^https?:|^run \d+|^sha [0-9a-f]{7,}/i.test(e.live)),
    }
  }
  const lanes = {}
  for (const [id, lane] of Object.entries(LANES)) lanes[id] = { ...lane, rows: [], prs: new Set(), gaps: new Set() }
  const unassigned = []
  for (const row of rows) {
    const id = Object.keys(LANES).find((k) => LANES[k].test(row.id))
    if (!id) { unassigned.push(row.id); continue }
    const proof = proofs(row)
    lanes[id].rows.push({ id: row.id, proof, status: row.status })
    for (const n of prNumbers(row.evidence.pr)) lanes[id].prs.add(n)
    if (row.evidence.gaps) lanes[id].gaps.add(row.evidence.gaps.slice(0, 160))
  }
  return { lanes, state, unassigned, rowsTotal: rows.length, rows }
}

const readJson = (f, d) => (existsSync(join(docs, f)) ? JSON.parse(readFileSync(join(docs, f), 'utf8')) : d)
// Budgets of a rebuilt page (src/test/compactRatchet.ts REBUILT_BUDGET, phone length 4 screens). Kept here as numbers so the matrix needs no TS build.
const BUDGET = { desktop: { screens: 1.6, bigBlocks: 4, nestedCards: 0, scrollAreas: 2, unreachable: 0, clipped: 0, outside: 0 }, phone: { screens: 4, bigBlocks: 4, nestedCards: 0, scrollAreas: 2, unreachable: 0, clipped: 0, outside: 0 } }
const within = (entry, budget) => Boolean(entry) && Object.entries(budget).every(([k, v]) => entry[k] !== undefined && entry[k] <= v)
export function compactOf(route, baseline, rebuilt) {
  if (rebuilt.includes(route)) return true
  const pick = (w) => Object.entries(baseline).find(([k]) => k.startsWith(`${route}@${w} `))?.[1]
  return within(pick('1440x900'), BUDGET.desktop) && within(pick('390x800'), BUDGET.phone)
}
const median = (a) => { const b = [...a].sort((x, y) => x - y); return b.length ? b[Math.floor(b.length / 2)] : null }
function compactLine(ids) {
  const initial = readJson('compact-initial.json', {})
  const now = readJson('compact-baseline.json', {})
  const route = (id) => id.split('#')[0]
  const at = (src, r) => Object.entries(src).find(([k]) => k.startsWith(`${r}@1440x900 `))?.[1]
  const routes = [...new Set(ids.map(route))].filter((r) => at(now, r) && at(initial, r))
  if (!routes.length) return 'لم تُقَس صفحات هذا المسار بعد'
  const pick = (src, k) => median(routes.map((r) => at(src, r)[k]))
  const big = (src) => routes.reduce((a, r) => a + at(src, r).bigBlocks, 0)
  return `${routes.length} صفحة مقيسة · الشاشات (وسيط) ${pick(initial, 'screens')} ← ${pick(now, 'screens')} · الكتل الكبيرة ${big(initial)} ← ${big(now)}`
}
const pct = (a, b) => (b ? Math.round((a / b) * 1000) / 10 : 0)

export function render() {
  const { lanes, state, unassigned, rowsTotal } = compute()
  const L = []
  let totalDone = 0, totalAll = 0
  const sum = []
  for (const [id, lane] of Object.entries(lanes)) {
    const n = lane.rows.length
    const done = lane.rows.reduce((a, r) => a + Object.values(r.proof).filter(Boolean).length, 0)
    const all = n * CRITERIA.length
    totalDone += done; totalAll += all
    sum.push({ id, lane, n, done, all })
  }
  // M10: the gate of spec section 8, each item checked against files, not against opinion.
  const crit = rowsOf(lanes).filter((r) => /^\/(dashboard$|platform$|integrations$|projects\/|leads|inbox|emails|tracking|automation|reports|r\/|pipeline|my-day|visits|notifications)/.test(r.id))
  const allHave = (k) => crit.length > 0 && crit.every((r) => r.proof[k])
  const repoFiles = (re) => existsSync(join(repo, re))
  const m10 = [
    ['قبل/بعد لكل صفحة حرجة (§8.1)', allHave('beforeAfter'), `${crit.filter((r) => r.proof.beforeAfter).length}/${crit.length} صفحة حرجة`],
    ['اختبار تفاعل لكل صفحة حرجة (§8.2)', allHave('interaction'), `${crit.filter((r) => r.proof.interaction).length}/${crit.length}`],
    ['مسح بصري آلي على 320/360/390/430/768/1024/1366/1440 (§8.3)', false, 'SWEEP_SUMMARY.md: 390 و1440 فقط (فاتح، عربي، مدير، Chromium)'],
    ['حراس مشتركة (§8.4): route inventory، i18n، تعريفات KPI، تطابق مكتبة التصميم', repoFiles('frontend/scripts/route-inventory.mjs') && repoFiles('frontend/scripts/check-i18n.mjs') && repoFiles('frontend/scripts/check-kpi-definitions.mjs'), 'ملفات الحراس موجودة'],
    ['تعريف إغلاق القسم لكل صفحة حرجة (§8.5): كل البنود السبعة', crit.length > 0 && crit.every((r) => Object.values(r.proof).every(Boolean)), `${crit.filter((r) => Object.values(r.proof).every(Boolean)).length}/${crit.length}`],
    ['تحقق حي بالعين على mohtam.pro (§8.6)', crit.length > 0 && crit.every((r) => r.proof.live), `${crit.filter((r) => r.proof.live).length}/${crit.length}`],
  ]
  const m10done = m10.filter((x) => x[1]).length

  L.push('# تقدم M1–M10 — مصفوفة تنفيذ مركزية', '')
  L.push('> مولَّدة بـ `npm run progress` من `matrix-evidence.json` و`pr-state.json` وملفات المستودع. لا تُحرَّر يدويًا. لا تقدير: بند لا يظهر دليله للسكربت لا يُحتسب.', '')
  L.push(`حالة الإنتاج المرجعية: ${state.production ? `\`${state.production.sha.slice(0, 8)}\` (تشغيل نشر ${state.production.run}، ${state.production.at})` : 'غير مسجَّلة (`npm run progress -- --refresh`)'} · خط الأساس: #519 · صفوف المصفوفة: ${rowsTotal}`, '')
  L.push('## المعادلة', '')
  L.push('نسبة اكتمال المسار = البنود المثبتة ÷ (عدد صفحاتها وتبويباتها × 7). البنود السبعة لكل صفحة، ولا يُحتسب بند إلا بدليل يراه السكربت:', '')
  CRITERIA.forEach(([, t], i) => L.push(`${i + 1}. ${t}`))
  L.push('', 'البند 7 صفر لكل الصفحات حتى يُفحص على الإنتاج بالعين ويُسجَّل في `live` مرجع خارجي (رابط أو رقم تشغيل أو sha). الصفحة بلا أي دليل مسجَّل تُحتسب بصفر من 6، لا تُستثنى من المقام.', '')
  L.push('## الملخص', '')
  L.push('| المسار | الصفحات | البنود المثبتة | نسبة الاكتمال | على الإنتاج | مُتحقَّق بالعين |', '|---|---|---|---|---|---|')
  for (const s of sum) {
    const prod = s.lane.rows.filter((r) => r.proof.production).length
    const live = s.lane.rows.filter((r) => r.proof.live).length
    L.push(`| ${s.id} ${s.lane.name} | ${s.n} | ${s.done}/${s.all} | ${pct(s.done, s.all)}% | ${prod}/${s.n} | ${live}/${s.n} |`)
  }
  L.push(`| M10 بوابة القبول والتحقق | 6 بنود (§8) | ${m10done}/6 | ${pct(m10done, 6)}% | — | — |`)
  L.push(`| المجموع (M1–M9) | ${sum.reduce((a, s) => a + s.n, 0)} | ${totalDone}/${totalAll} | ${pct(totalDone, totalAll)}% | | |`, '')
  if (unassigned.length) L.push(`صفوف بلا مسار (تحتاج تعيينًا في \`LANES\`): ${unassigned.join(', ')}`, '')
  for (const s of sum) {
    const rowsOpen = [...s.lane.prs].filter((n) => state.prs[n]?.state === 'open')
    const rowsMerged = [...s.lane.prs].filter((n) => state.prs[n]?.state === 'merged')
    const inProd = rowsMerged.filter((n) => state.prs[n].inProduction)
    L.push(`## ${s.id} — ${s.lane.name}`, '')
    L.push(`- **المستهدف (المواصفة):** ${s.lane.target}`)
    L.push('- **الوضع السابق (#519):** كل الصفحات على التصميم السابق للتقرير الأساسي؛ لا قبل/بعد مسجَّل لها خارج هذه المصفوفة.')
    L.push(`- **المنفذ:** coded ${s.lane.prs.size} · merged ${rowsMerged.length} · deployed ${inProd.length} · verified-by-eye 0`)
    L.push(`- **الجاري (PRs مفتوحة):** ${rowsOpen.length ? rowsOpen.map((n) => `#${n}`).join(', ') : 'لا شيء مفتوح في الأدلة'}`)
    L.push(`- **الواصل للإنتاج:** ${inProd.length ? inProd.map((n) => `#${n}`).join(', ') + ` ضمن \`${state.production.sha.slice(0, 8)}\`` : 'لا شيء مثبت'}`)
    L.push(`- **الاكتمال:** ${s.done}/${s.all} = ${pct(s.done, s.all)}%`)
    L.push(`- **التصميم المدمج (قياس قبل ← بعد، مساحة الاختبار المحلية، 1440×900 عربي فاتح):** ${compactLine(s.lane.rows.map((r) => r.id))}`)
    const gaps = [...s.lane.gaps].slice(0, 6)
    L.push(`- **الفجوات المسجَّلة:** ${gaps.length ? '' : 'لا شيء مسجَّل (لا يعني اكتمالًا)'}`)
    gaps.forEach((g) => L.push(`  - ${g}`))
    L.push('', '| الصفحة | ' + CRITERIA.map((c, i) => i + 1).join(' | ') + ' | مثبت |', '|---|' + CRITERIA.map(() => '---').join('|') + '|---|')
    for (const r of s.lane.rows) L.push(`| \`${r.id}\` | ${CRITERIA.map(([k]) => (r.proof[k] ? '✔' : '·')).join(' | ')} | ${Object.values(r.proof).filter(Boolean).length}/7 |`)
    L.push('')
  }
  const jd = JSON.parse(readFileSync(join(docs, 'journeys.json'), 'utf8'))
  L.push('## أربعة مقاييس منفصلة', '', '| المقياس | ماذا يعني | القيمة الآن |', '|---|---|---|')
  L.push('| تغطية الاختبارات | معيار له ملف اختبار مرتبط | انظر جدول الأبعاد (لا يُستعمل كنسبة اكتمال) |')
  L.push('| اكتمال الوظائف | رحلة كاملة خادم + واجهة تعمل | ' + jd.journeys.filter((j) => j.real && specExists(j.spec)).length + '/' + jd.journeys.length + ' رحلات مثبتة بملف حقيقي |')
  L.push('| نضج المنتج | قيمة تشغيلية وتحليلية وذكاء إجراءات مقارنةً بـ CampaignsHub | غير مقيس بعد؛ يحتاج مراجعة بشرية لكل شاشة |')
  L.push('| النشر والتحقق الفعلي | منشور على الإنتاج ومُشاهَد | نشر: `' + state.production.sha.slice(0, 8) + '` · مُشاهَد بالعين: 0 |', '')
  L.push('## الرحلات السبع', '', '| الرحلة | المسؤول | الملف | ملفه موجود | رحلة حقيقية؟ | النوع | الفجوات | القيمة المتاحة |', '|---|---|---|---|---|---|---|---|')
  for (const j of jd.journeys) L.push(`| ${j.name} | ${j.owner} | \`${j.spec}\` | ${specExists(j.spec) ? '✔' : '·'} | ${j.real ? 'نعم' : 'لا'} | ${j.kind} | ${j.gaps.join('؛ ')} | ${j.value} |`)
  L.push('', '**تسليم المسؤوليات:** كل رحلة لها مسؤول واحد؛ M10 يراجع أن الاختبار رحلة (خادم + واجهة) لا فحص وجود عناصر، ويسجّل الفجوة هنا قبل أن يُعدّ أي معيار مغطًّى.', '')
  L.push('## إعدادات المالك في قائمة واحدة', '', '(الأسماء فقط، لا قيم سرية؛ التفصيل في `docs/OWNER_ACTIONS.md`)', '')
  jd.ownerSettings.forEach((x, i) => L.push(`${i + 1}. ${x}`))
  L.push('')
  const dims = dimensions(state)
  L.push('## أبعاد اكتمال المنتج (11)', '')
  L.push('> مصدر المعايير `docs/redesign/dimensions.json`. النسبة = المعايير التي تحققت كل أدلتها ÷ كل معايير البعد. الدليل ملف اختبار موجود (خادم و/أو متصفح) أو نشر مسجَّل أو مرجع حي في `live-evidence.json`. وجود الاختبار يثبت أنه مكتوب ومرتبط بالوظيفة لا أنها تعمل على الإنتاج؛ لذلك بعد «النشر والتحقق الفعلي» يبقى صفرًا حتى يُسجَّل فحص حي.', '')
  L.push('| البعد | معايير مغطاة باختبار/دليل | النسبة المغطاة | على الإنتاج بالعين |', '|---|---|---|---|')
  for (const d of dims) { const lv = d.functions.flatMap((f) => f.criteria).filter((c) => c.evidence.some((e) => e.live)); L.push(`| ${d.name} | ${d.met}/${d.total} | ${pct(d.met, d.total)}% | ${lv.length ? `${lv.filter((c) => c.met).length}/${lv.length}` : 'غير مقيس'} |`) }
  const tm = dims.reduce((a, d) => a + d.met, 0), tt = dims.reduce((a, d) => a + d.total, 0)
  L.push(`| الإجمالي (كل المعايير) | ${tm}/${tt} | ${pct(tm, tt)}% | 0 معيار حي مُسجَّل |`, '', '**تنبيه:** «مغطاة» تعني أن الاختبار المرتبط بالمعيار موجود في المستودع، لا أن الوظيفة مكتملة للمستخدم؛ هذا الرقم يقيس التغطية فقط، ومعيار الاكتمال الحقيقي هو عمود «على الإنتاج بالعين» وهو صفر حتى يُسجَّل فحص حي في `live-evidence.json`.', '')
  for (const d of dims) {
    L.push(`### ${d.name} — ${d.met}/${d.total}`, '')
    for (const f of d.functions) {
      L.push(`- **${f.name}**`)
      for (const c of f.criteria) L.push(`  - ${c.met ? '✔' : '·'} ${c.text}${c.met ? '' : ` — ينقص: ${c.missing.map((e) => e.file ?? (e.live ? `تحقق حي ${e.live}` : e.production ? 'نشر مسجَّل' : e.pr ? `PR #${e.pr} غير مدموج` : e.deployLog ?? '?')).join('، ')}`}`)
    }
    L.push('')
  }
  L.push('## M10 — QA وبوابة القبول والتحقق', '')
  L.push('- **المستهدف:** §8 من المواصفة: ستة شروط قبل الانتقال إلى LIVE_VERIFIED.')
  L.push(`- **الاكتمال:** ${m10done}/6 = ${pct(m10done, 6)}%`, '', '| الشرط | مثبت | الدليل |', '|---|---|---|')
  for (const [t, ok, ev] of m10) L.push(`| ${t} | ${ok ? '✔' : '·'} | ${ev} |`)
  L.push('', 'أدوات M10 المنفذة: `route-inventory.mjs`، `check-i18n.mjs`، `check-kpi-definitions.mjs`، `qa-sweep.spec.ts`، `review-lane.mjs`، وتقسيم E2E إلى شرائح (#691).', '')
  return L.join('\n')
}

function specExists(f) { return existsSync(join(root, 'e2e/specs', f)) || existsSync(join(root, '..', 'backend/tests/Feature', f)) }

function rowsOf(lanes) { return Object.values(lanes).flatMap((l) => l.rows) }

const arg = process.argv[2]
if (process.argv[1]?.endsWith('progress.mjs')) {
  if (arg === '--refresh') refresh()
  else if (arg === '--write') { writeFileSync(out, render()); console.log(`wrote ${out}`) }
  else if (arg === '--check') { if (!existsSync(out) || readFileSync(out, 'utf8') !== render()) { console.error('PROGRESS.md is stale: run `npm run progress`'); process.exit(1) } console.log('PROGRESS.md is current') }
  else console.log(render())
}
