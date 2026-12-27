import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

/**
 * A number that links to the lead list is only honest if the list reads every filter the link carries: a parameter the
 * page ignores opens every lead under a number that counted a few. This scans every literal `/leads?...` link in the app
 * and compares its parameter names with the ones the lead list page reads.
 */
const SRC = join(__dirname, '..')

function files(dir: string): string[] {
  return readdirSync(dir).flatMap((f) => {
    const p = join(dir, f)
    return statSync(p).isDirectory() ? files(p) : /\.(ts|tsx)$/.test(f) && !/\.test\.tsx?$/.test(f) ? [p] : []
  })
}

describe('links to the lead list', () => {
  const page = readFileSync(join(SRC, 'pages/Leads.tsx'), 'utf8')
  // Every name the page reads from the address: searchParams.get('x'), getAll('x'), multi('x'), plus bracket families.
  const read = new Set([...page.matchAll(/(?:get|getAll|multi|has)\(\s*[`'"]([a-z_]+)(?:\[\])?[`'"]/g)].map((m) => m[1]))
  const families = ['hier', 'cf']
  // Parameters other screens own on the same address, never filters of the list.
  const neutral = new Set(['page', 'sort', 'direction', 'per_page', 'q', 'search', 'return', 'from'])

  const links: { file: string; name: string; link: string }[] = []
  for (const file of files(SRC)) {
    for (const m of readFileSync(file, 'utf8').matchAll(/['"`]\/leads\?([^'"`]*)['"`]/g)) {
      const query = m[1].replace(/\$\{[^}]*\}/g, '')
      for (const part of query.split('&')) {
        const name = part.split('=')[0].replace(/\[\w*\]$/, '').replace(/\[\]$/, '')
        if (/^[a-z][a-z_]*$/.test(name)) links.push({ file: file.replace(SRC, 'src'), name, link: m[0] })
      }
    }
  }

  it('finds the links', () => {
    expect(links.length).toBeGreaterThan(40)
  })

  it('every parameter a link carries is read by the lead list', () => {
    const ignored = links.filter(({ name }) => !read.has(name) && !families.includes(name) && !neutral.has(name))
    expect(ignored.map((l) => `${l.name} in ${l.file}`)).toEqual([])
  })
})
