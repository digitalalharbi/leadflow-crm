#!/usr/bin/env node
// Summarises e2e/.qa-report/*.jsonl written by the QA sweep: findings per kind and per route, hard first.
import { readFileSync, readdirSync, existsSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'
const dir = join(dirname(fileURLToPath(import.meta.url)), '..', 'e2e', '.qa-report')
if (!existsSync(dir)) { console.log('no QA report: run `npm run qa` first'); process.exit(0) }
const rows = readdirSync(dir).filter((f) => f.endsWith('.jsonl')).flatMap((f) => readFileSync(join(dir, f), 'utf8').split('\n').filter(Boolean).map((l) => ({ engine: f.replace('.jsonl', ''), ...JSON.parse(l) })))
const by = (key) => rows.reduce((a, r) => { const k = key(r); (a[k] ??= []).push(r); return a }, {})
for (const hard of [true, false]) {
  const subset = rows.filter((r) => r.hard === hard)
  console.log(`\n${hard ? 'HARD' : 'SOFT'} findings: ${subset.length}`)
  for (const [kind, list] of Object.entries(by((r) => r.kind)).filter(([, l]) => l[0].hard === hard)) {
    console.log(`  ${kind}: ${list.length}`)
    const routes = [...new Set(list.map((r) => `${r.role} ${r.landed}${r.view ? ' ' + r.view : ''} @${r.width}`))]
    routes.slice(0, 8).forEach((r) => console.log(`     ${r}`))
    if (routes.length > 8) console.log(`     ... ${routes.length - 8} more`)
  }
}
