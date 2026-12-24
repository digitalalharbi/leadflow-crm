#!/usr/bin/env node
// "No duplicate KPI definitions": a KPI has one definition (the backend's LeadCounters and the shared board maths), and a screen
// shows the number it is given. This is a ratchet: it counts the places a screen derives a rate or a lead count itself, records
// today's count per file in scripts/kpi-baseline.json, and fails when a file gains one. Lowering is always welcome
// (`node scripts/check-kpi-definitions.mjs --update` after removing one). It cannot judge a derivation, only stop new ones.
import { readFileSync, readdirSync, statSync, writeFileSync, existsSync } from 'node:fs'
import { join, dirname, relative } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = join(dirname(fileURLToPath(import.meta.url)), '..')
const baselineFile = join(root, 'scripts', 'kpi-baseline.json')
/** The shared places allowed to do arithmetic on KPIs. */
const ALLOWED = [/^src\/components\/boards\/boardMath\.ts$/, /^src\/lib\/format/, /^src\/components\/charts\//, /^src\/components\/visual\//]
const PATTERNS = [
  { name: 'rate', re: /(?:\/[^/\n]+)\*\s*100|\*\s*100\s*\/|Math\.round\([^)]*\*\s*100\s*\/|\b(?:rate|pct|percent)\w*\s*=\s*[^;\n]*\/[^;\n]*(?:\*\s*100)/ },
  { name: 'lead-count', re: /\bleads?\.filter\(|\bleads?\.reduce\(|\bleads\??\.length\b/ },
]

function walk(dir, out = []) {
  for (const e of readdirSync(dir)) {
    const p = join(dir, e)
    if (statSync(p).isDirectory()) walk(p, out)
    else if (/\.(ts|tsx)$/.test(e) && !/\.(test|spec)\.tsx?$/.test(e)) out.push(p)
  }
  return out
}

const counts = {}
for (const file of walk(join(root, 'src'))) {
  const rel = relative(root, file)
  if (ALLOWED.some((a) => a.test(rel))) continue
  let n = 0
  for (const line of readFileSync(file, 'utf8').split('\n')) {
    if (/^\s*(\/\/|\*|\/\*)/.test(line)) continue
    for (const p of PATTERNS) if (p.re.test(line)) n++
  }
  if (n) counts[rel] = n
}

if (process.argv.includes('--update')) {
  writeFileSync(baselineFile, JSON.stringify(Object.fromEntries(Object.entries(counts).sort()), null, 1) + '\n')
  console.log(`kpi baseline written: ${Object.keys(counts).length} files, ${Object.values(counts).reduce((a, b) => a + b, 0)} derivations`)
  process.exit(0)
}

const base = existsSync(baselineFile) ? JSON.parse(readFileSync(baselineFile, 'utf8')) : {}
const problems = []
for (const [f, n] of Object.entries(counts)) if (n > (base[f] ?? 0)) problems.push(`${f}: ${n} screen-side KPI derivations, baseline ${base[f] ?? 0}. Use the backend figure (LeadCounters / the report payload) or the shared board maths instead of deriving it again`)
if (problems.length) { console.error('check-kpi-definitions failed:\n  ' + problems.join('\n  ')); process.exit(1) }
const total = Object.values(counts).reduce((a, b) => a + b, 0)
const was = Object.values(base).reduce((a, b) => a + b, 0)
console.log(`kpi definitions ok (${total} screen-side derivations, baseline ${was}${total < was ? ' — lower: run --update to lock it in' : ''})`)
