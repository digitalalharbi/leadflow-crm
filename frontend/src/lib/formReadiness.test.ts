import { describe, expect, it } from 'vitest'
import type { FormField } from '@/features/hub'
import { blockers, readiness } from './formReadiness'

const field = (over: Partial<FormField>): FormField => ({ key: 'k', type: 'text', label: 'x', required: false, hidden: false, mapping: 'none', ...over })
const base = { fields: [field({ type: 'phone', required: true, mapping: 'lead.phone' }), field({ mapping: 'lead.full_name' })], consentRequired: true, consentText: 'أوافق', privacyUrl: 'https://x.sa/p', projectId: 'p1', ctaLabel: 'أرسل', linkCount: 1 }

describe('readiness', () => {
  it('passes a page that can reach the person, has consent worded, a project, a button and a link', () => {
    expect(readiness(base).every((r) => r.ok)).toBe(true)
  })
  it('blocks a page whose phone is optional or hidden, but only that', () => {
    const r = readiness({ ...base, fields: [field({ type: 'phone', required: false, mapping: 'lead.phone' })], projectId: null })
    expect(blockers(r).map((b) => b.key)).toEqual(['phone'])
    expect(r.find((x) => x.key === 'project')?.ok).toBe(false)
    expect(readiness({ ...base, fields: [field({ type: 'phone', required: true, hidden: true, mapping: 'lead.phone' })] })[0].ok).toBe(false)
  })
  it('wants consent worded only when consent is asked for', () => {
    expect(readiness({ ...base, consentText: '' }).find((r) => r.key === 'consent')?.ok).toBe(false)
    expect(readiness({ ...base, consentRequired: false, consentText: '' }).find((r) => r.key === 'consent')?.ok).toBe(true)
  })
})
