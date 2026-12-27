import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import i18n from '@/i18n'

/**
 * Every element the server lists for the access screen (`backend/config/features.php`, `elements`) has a name in Arabic and in
 * English under `access.element.<key>`. A missing one renders as its own path on the access screen, and the governance
 * screen test only notices the ones it happens to mock. This reads the server's own list, so a new element without words
 * fails here, in the pull request that adds it, not later in someone else's.
 */
function serverElementKeys(): string[] {
  const source = readFileSync(resolve(__dirname, '../../../backend/config/features.php'), 'utf8')
  const start = source.indexOf("'elements'")
  expect(start, 'features.php has an elements list').toBeGreaterThan(-1)
  const block = source.slice(start)
  return Array.from(block.matchAll(/^\s+'([a-z_]+(?:\.[a-z_]+)+)'\s*=>\s*\['kind'/gm)).map((m) => m[1])
}

describe('access element names', () => {
  const keys = serverElementKeys()

  it('reads a real list from the server config', () => {
    expect(keys.length).toBeGreaterThan(10)
  })

  for (const lng of ['ar', 'en']) {
    it(`every server element has a ${lng} name`, () => {
      const missing = keys.filter((key) => !i18n.exists(`access.element.${key}`, { lng, fallbackLng: false }))
      expect(missing, `no access.element.* translation in ${lng}`).toEqual([])
    })
  }
})
