import { readFileSync } from 'node:fs'
import path from 'node:path'
import { describe, expect, it } from 'vitest'
import { tagSource } from './landingTags'

/**
 * The strict script policy lives in nginx (docker/nginx/spa.conf), the scripts the app loads live here. These tests keep the
 * two in step, so a new tag host cannot ship without the policy knowing it, and an inline script cannot slip into the
 * page without the policy being weakened on purpose.
 */
const root = path.resolve(__dirname, '../../..')
const conf = readFileSync(path.join(root, 'docker/nginx/spa.conf'), 'utf8')
const html = readFileSync(path.join(root, 'frontend/index.html'), 'utf8')

const policy = /map \$server_port \$csp_script_policy \{\s*default "([^"]+)";/.exec(conf)?.[1] ?? ''
const sources = /script-src ([^;]+);/.exec(policy)?.[1].split(/\s+/) ?? []

const KINDS = ['ga4', 'google_ads', 'gtm_web', 'meta', 'tiktok', 'snapchat', 'linkedin', 'x']

const allows = (url: string): boolean => {
  const origin = new URL(url).origin
  return sources.some((s) => s === origin || (s.startsWith('https://*.') && new URL(url).hostname.endsWith(s.slice('https://*'.length))))
}

describe('the strict script policy', () => {
  it('is defined once, and never allows inline or eval', () => {
    expect(policy).not.toBe('')
    expect(sources).toContain("'self'")
    expect(policy).not.toMatch(/unsafe-inline|unsafe-eval|\sdata:|\sblob:|\s\*(\s|;|$)/)
    expect(policy).toContain("script-src-attr 'none'")
    expect(policy).toContain("object-src 'none'")
  })

  it('allows every host a landing-page tag loads from', () => {
    for (const kind of KINDS) {
      const url = tagSource({ kind, id: 'ABCD1234' })
      expect(url, kind).not.toBeNull()
      expect(allows(url!), `${kind}: ${url}`).toBe(true)
    }
  })

  it('allows the Google file picker, which is loaded only on request', () => {
    expect(allows('https://apis.google.com/js/api.js')).toBe(true)
  })

  it('starts report-only and carries the one-word switch to enforce', () => {
    expect(conf).toMatch(/map \$server_port \$csp_script_mode \{\s*default report;/)
    expect(conf).toMatch(/enforce \$csp_script_policy;/)
  })

  it('is sent from every location that serves the app shell with headers of its own', () => {
    for (const block of ['location = /index.html', 'location ~ ^/(login|platform|dashboard)(/|$)', 'location ~ "^/(?:r|reports/share)/']) {
      const start = conf.indexOf(block)
      expect(start, block).toBeGreaterThan(-1)
      const body = conf.slice(start, conf.indexOf('\n    }\n', start))
      expect(body, block).toContain('Content-Security-Policy-Report-Only $csp_script_report_only')
    }
  })
})

describe('the page the build starts from', () => {
  const scripts = [...html.matchAll(/<script\b([^>]*)>([\s\S]*?)<\/script>/g)]

  it('has no inline script that runs: one bundle by address, and data blocks only', () => {
    expect(scripts.length).toBeGreaterThan(0)

    for (const [, attrs, body] of scripts) {
      const isData = /type="application\/ld\+json"/.test(attrs)
      const isBundle = /\bsrc="\/src\/main\.tsx"/.test(attrs) && body.trim() === ''
      expect(isData || isBundle, `an inline script would be blocked: ${attrs}`).toBe(true)
    }
  })

  it('has no inline event handler attribute', () => {
    expect(html).not.toMatch(/\son[a-z]+\s*=\s*["']/i)
    expect(html).not.toMatch(/href\s*=\s*["']javascript:/i)
  })
})
