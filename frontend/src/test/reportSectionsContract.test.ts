import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import ar from '@/i18n/ar'
import en from '@/i18n/en'

/**
 * A section the server registers for external reports (`ReportTemplates::SECTIONS`) reaches the settings screen on its
 * own, so it needs a name in both languages the day it is added: an analytics component added on the server without one
 * would show its raw key to the owner who chooses what the client sees. Read from the PHP itself, like routePermission.ts.
 */
const php = readFileSync(resolve(process.cwd(), '../backend/app/Domain/Reports/ReportTemplates.php'), 'utf8')
const block = php.slice(php.indexOf('public const SECTIONS = ['), php.indexOf('];', php.indexOf('public const SECTIONS = [')))
const keys = Array.from(block.replace(/\/\/.*$/gm, '').matchAll(/'([a-z_]+)'/g)).map((m) => m[1])

const label = (dict: unknown, key: string) => ((dict as { share?: { section?: Record<string, unknown> } }).share?.section ?? {})[key]

describe('the report sections the server registers', () => {
  it('reads a non-trivial registry', () => {
    expect(keys.length).toBeGreaterThan(20)
  })

  it('every one has a name in Arabic and in English', () => {
    expect(keys.filter((k) => typeof label(ar, k) !== 'string')).toEqual([])
    expect(keys.filter((k) => typeof label(en, k) !== 'string')).toEqual([])
  })
})
