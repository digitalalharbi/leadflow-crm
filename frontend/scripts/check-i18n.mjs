// Fast integrity check for the translation files and for merge leftovers.
// Run after resolving any conflict and before pushing: `npm run check:i18n`.
// It parses ar.ts and en.ts with the TypeScript parser (syntax only, no type
// check) and refuses conflict markers anywhere in src/ and docs/.
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'
import ts from 'typescript'
import { findDuplicateKeys } from './lib/i18nDuplicates.mjs'

const root = join(dirname(fileURLToPath(import.meta.url)), '..')
const problems = []

for (const name of ['ar', 'en']) {
  const file = join(root, 'src', 'i18n', `${name}.ts`)
  const text = readFileSync(file, 'utf8')
  const source = ts.createSourceFile(file, text, ts.ScriptTarget.Latest, true, ts.ScriptKind.TS)
  for (const d of source.parseDiagnostics ?? []) {
    const { line, character } = source.getLineAndCharacterOfPosition(d.start ?? 0)
    problems.push(`${name}.ts:${line + 1}:${character + 1} ${ts.flattenDiagnosticMessageText(d.messageText, '\n')}`)
  }
}

// Duplicate keys (see scripts/lib/i18nDuplicates.mjs): checked in both languages and the public-page bundles.
for (const name of ['ar', 'en', 'publicPage.ar', 'publicPage.en']) {
  let text
  try { text = readFileSync(join(root, 'src', 'i18n', `${name}.ts`), 'utf8') } catch { continue }
  problems.push(...findDuplicateKeys(text, `${name}.ts`))
}

const marker = /^(<{7}( |$)|={7}$|>{7}( |$))/m
const roots = [join(root, 'src'), join(root, '..', 'docs')]
const skip = new Set(['node_modules', 'dist', '.git'])
function walk(dir) {
  for (const entry of readdirSync(dir)) {
    if (skip.has(entry)) continue
    const path = join(dir, entry)
    const info = statSync(path)
    if (info.isDirectory()) walk(path)
    else if (/\.(tsx?|css|md|json|mjs)$/.test(entry) && marker.test(readFileSync(path, 'utf8'))) {
      problems.push(`${path.replace(join(root, '..') + '/', '')} still holds a merge conflict marker`)
    }
  }
}
for (const dir of roots) {
  try { walk(dir) } catch { /* docs/ may be absent in a partial checkout */ }
}

if (problems.length) {
  console.error('check:i18n failed:\n  ' + problems.join('\n  '))
  process.exit(1)
}
console.log('check:i18n ok')
