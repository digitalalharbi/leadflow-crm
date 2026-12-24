import ts from 'typescript'
import { describe, expect, it } from 'vitest'
import ar from './ar'
import en from './en'

/**
 * The translation contract, in three promises that `coverage.test.ts` does not make:
 *
 *  1. no object in a translation file repeats a key (a second `consent_revoked` silently wins and the first text is lost;
 *     a merge that keeps both sides produces exactly this and compiles);
 *  2. Arabic and English have the same leaves, so a string added in one language never reads as a raw key in the other;
 *  3. every key written in code with double quotes or through `i18n.t(...)` exists in both languages too
 *     (`coverage.test.ts` reads single-quoted `t('...')` only).
 *
 * Files read through Vite, as in coverage.test.ts, because the app's tsconfig leaves node's types out.
 */

const raw: Record<string, string> = import.meta.glob('/src/**/*.{ts,tsx}', { query: '?raw', import: 'default', eager: true })

const translationFiles = Object.entries(raw).filter(([path]) => /\/src\/i18n\/(ar|en|publicPage\.ar|publicPage\.en)\.ts$/.test(path))

type Bundle = Record<string, unknown>

function leaves(node: unknown, prefix = ''): string[] {
  if (node && typeof node === 'object' && !Array.isArray(node)) {
    return Object.entries(node as Bundle).flatMap(([key, value]) => leaves(value, prefix ? `${prefix}.${key}` : key))
  }

  return [prefix]
}

const PLURAL = /_(zero|one|two|few|many|other)$/

/** Plural variants are one logical key: `count_one`/`count_other` never need a twin spelling in the other language. */
function logical(keys: string[]): Set<string> {
  return new Set(keys.map((key) => key.replace(PLURAL, '')))
}

function duplicateKeys(path: string, text: string): string[] {
  const source = ts.createSourceFile(path, text, ts.ScriptTarget.Latest, true, ts.ScriptKind.TS)
  const found: string[] = []

  const visit = (node: ts.Node, trail: string[]): void => {
    if (ts.isObjectLiteralExpression(node)) {
      const seen = new Map<string, number>()

      for (const property of node.properties) {
        const name = property.name && (ts.isIdentifier(property.name) || ts.isStringLiteralLike(property.name)) ? property.name.text : null

        if (name !== null) {
          seen.set(name, (seen.get(name) ?? 0) + 1)

          if (seen.get(name) === 2) {
            const { line } = source.getLineAndCharacterOfPosition(property.getStart())
            found.push(`${[...trail, name].join('.')}  (${path.replace('/src/i18n/', '')}:${line + 1})`)
          }
        }

        if (ts.isPropertyAssignment(property)) {
          visit(property.initializer, name === null ? trail : [...trail, name])
        }
      }

      return
    }

    ts.forEachChild(node, (child) => visit(child, trail))
  }

  visit(source, [])

  return found
}

describe('translation files', () => {
  it('reads the translation files', () => {
    expect(translationFiles.length).toBe(4)
  })

  it.each(translationFiles)('%s repeats no key inside one object', (path, text) => {
    expect(duplicateKeys(path, text)).toEqual([])
  })

  it('Arabic and English have the same keys', () => {
    const inAr = logical(leaves(ar))
    const inEn = logical(leaves(en))
    const onlyAr = [...inAr].filter((key) => !inEn.has(key))
    const onlyEn = [...inEn].filter((key) => !inAr.has(key))

    expect({ onlyAr: onlyAr.slice(0, 40), onlyEn: onlyEn.slice(0, 40), counts: [onlyAr.length, onlyEn.length] }).toEqual({ onlyAr: [], onlyEn: [], counts: [0, 0] })
  })
})

function resolveLeaf(bundle: Bundle, key: string): unknown {
  return key.split('.').reduce<unknown>((node, part) => (node && typeof node === 'object' ? (node as Bundle)[part] : undefined), bundle)
}

function hasString(bundle: Bundle, key: string): boolean {
  if (typeof resolveLeaf(bundle, key) === 'string') {
    return true
  }

  const parts = key.split('.')
  const leaf = parts.pop() as string
  const parent = resolveLeaf(bundle, parts.join('.'))

  return !!parent && typeof parent === 'object' && ['zero', 'one', 'two', 'few', 'many', 'other'].some((c) => typeof (parent as Bundle)[`${leaf}_${c}`] === 'string')
}

describe('keys written another way in code', () => {
  const code = Object.entries(raw).filter(([path]) => !/\.test\.tsx?$/.test(path) && !/\/src\/i18n\//.test(path))
  const used = code.flatMap(([file, text]) =>
    [...text.matchAll(/\b(?:i18n\.t|\bt)\(\s*"([A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)+)"/g)].map((match) => ({ key: match[1], file })),
  )

  it.each([
    ['ar', ar as Bundle],
    ['en', en as Bundle],
  ])('%s has every double-quoted or i18n.t key', (_language, bundle) => {
    const missing = used.filter(({ key }) => !hasString(bundle, key)).map(({ key, file }) => `${key}  (${file})`)

    expect([...new Set(missing)]).toEqual([])
  })

  it('i18n.t with a single-quoted key exists in both languages', () => {
    const keys = code.flatMap(([, text]) => [...text.matchAll(/\bi18n\.t\(\s*'([A-Za-z0-9_.]+)'/g)].map((m) => m[1]))
    const missing = keys.filter((key) => !hasString(ar as Bundle, key) || !hasString(en as Bundle, key))

    expect([...new Set(missing)]).toEqual([])
  })
})
