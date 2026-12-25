import type { FormField } from '@/features/hub'

export type ReadinessKey = 'phone' | 'name' | 'consent' | 'project' | 'button' | 'link'
export interface Readiness { key: ReadinessKey; ok: boolean; /** A blocker stops the page doing its job (no way to reach the person); the rest are advice. */ blocker: boolean }

interface Input {
  fields: FormField[]
  consentRequired: boolean
  consentText: string | null | undefined
  privacyUrl: string | null | undefined
  projectId: string | null | undefined
  ctaLabel: string | null | undefined
  linkCount: number
}

const asked = (f: FormField) => !f.hidden && !['heading', 'paragraph', 'divider'].includes(f.type)

/**
 * What a page needs before it is sent out to strangers: a way to reach the person (a required phone), a name, consent worded
 * when it is asked for, a project to land the lead in, a button that says something, and at least one link that opens it.
 * Pure, so the same answer drives the strip in the builder and the tests.
 */
export function readiness(i: Input): Readiness[] {
  const phone = i.fields.some((f) => asked(f) && (f.type === 'phone' || f.mapping === 'lead.phone') && f.required)
  const name = i.fields.some((f) => asked(f) && (f.mapping === 'lead.full_name' || f.mapping === 'lead.name'))

  return [
    { key: 'phone', ok: phone, blocker: true },
    { key: 'name', ok: name, blocker: false },
    { key: 'consent', ok: !i.consentRequired || (!!i.consentText?.trim() && !!i.privacyUrl?.trim()), blocker: false },
    { key: 'project', ok: !!i.projectId, blocker: false },
    { key: 'button', ok: !!i.ctaLabel?.trim(), blocker: false },
    { key: 'link', ok: i.linkCount > 0, blocker: false },
  ]
}

export const blockers = (r: Readiness[]) => r.filter((x) => x.blocker && !x.ok)
