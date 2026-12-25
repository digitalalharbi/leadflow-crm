import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import roles from './rolePermissions.json'

/**
 * `rolePermissions.json` is the role table of `backend/config/permissions.php`, copied so the role sweep can
 * use it. This reads the PHP itself and fails on any difference — a role added, removed or changed on the
 * server cannot leave the copy silently behind.
 */
const php = readFileSync(resolve(process.cwd(), '../backend/config/permissions.php'), 'utf8')

function list(source: string, name: string): string[] {
  const body = source.match(new RegExp(`'${name}' => \\[([\\s\\S]*?)\\],\\n`))?.[1] ?? ''
  return Array.from(body.matchAll(/'([a-z_]+)'/g)).map((m) => m[1])
}

function parse(): Record<string, string[]> {
  const resources = list(php, 'resources')
  const actions = list(php, 'actions')
  const block = php.slice(php.indexOf("'roles' => ["), php.indexOf("'descriptions' => ["))
  const out: Record<string, string[]> = {}
  const headers = Array.from(block.matchAll(/^ {8}'([a-z_]+)' => (\[|'\*')/gm))

  headers.forEach((h, i) => {
    const name = h[1]
    if (h[2] === "'*'") {
      out[name] = resources.flatMap((r) => actions.map((a) => `${r}.${a}`))
      return
    }
    const body = block.slice(h.index! + h[0].length, headers[i + 1]?.index ?? block.length)
    const grants: string[] = []
    for (const m of body.matchAll(/'([a-z_]+)' => \[([^\]]*)\]/g)) {
      for (const a of m[2].matchAll(/'([a-z_]+)'/g)) grants.push(`${m[1]}.${a[1]}`)
    }
    out[name] = grants
  })

  return out
}

describe('rolePermissions.json', () => {
  const server = parse()

  it('reads the server table', () => {
    expect(Object.keys(server).length).toBeGreaterThanOrEqual(9)
    expect(server.admin.length).toBeGreaterThan(100)
  })

  it('names the same roles as permissions.php', () => {
    expect(Object.keys(roles).toSorted()).toEqual(Object.keys(server).toSorted())
  })

  it.each(Object.keys(server))('holds exactly what %s holds on the server', (role) => {
    expect((roles as Record<string, string[]>)[role].toSorted()).toEqual(server[role].toSorted())
  })
})
