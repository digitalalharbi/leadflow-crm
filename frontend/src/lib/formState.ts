import type { LandingForm } from '@/features/hub'
import type { Tone } from '@/components/visual/tones'

export type FormState = 'live' | 'unpublished' | 'draft' | 'paused' | 'archived'

/** What a page is, to the visitor and to the manager: live and current, live with edits nobody has published, or not live. */
export function formState(f: Pick<LandingForm, 'status' | 'has_unpublished_changes'>): FormState {
  if (f.status === 'published') return f.has_unpublished_changes ? 'unpublished' : 'live'

  return f.status
}

export const FORM_TONE: Record<FormState, Tone> = { live: 'good', unpublished: 'warn', draft: 'neutral', paused: 'warn', archived: 'neutral' }

/** Questions a visitor actually answers: headings, paragraphs and dividers are not questions, a hidden field is not asked. */
export const askedFields = (f: Pick<LandingForm, 'fields'>) => f.fields.filter((x) => !x.hidden && !['heading', 'paragraph', 'divider'].includes(x.type))
