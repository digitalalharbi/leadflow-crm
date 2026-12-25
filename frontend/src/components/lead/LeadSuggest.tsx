import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { CalendarClock, ClipboardCheck, ShieldCheck } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Button, Modal } from '@/components/ui'
import type { BriefReason } from '@/components/lead/LeadBrief'
import { changeLeadStatus } from '@/features/leads'
import { recordOutcome } from '@/features/work'
import { useApiError } from '@/hooks/useApiError'
import { apiPost } from '@/lib/api'
import { useUi } from '@/stores/ui'
import type { Lead } from '@/types/api'

export type SuggestKey = 'qualify' | 'followup' | 'outcome'
export interface Suggestion { key: SuggestKey; Icon: LucideIcon; why: BriefReason | null }

/** The reasons each suggestion answers to, most telling first: the action is offered because of one of them, never in the air. */
const BECAUSE: Record<SuggestKey, string[]> = {
  qualify: ['hot', 'priority', 'last'],
  followup: ['overdue', 'never', 'last'],
  outcome: ['sla', 'never', 'last'],
}

const OPEN = (lead: Lead) => lead.status !== 'won' && lead.status !== 'lost'

/**
 * What to do next, one tap each, from what the record says: qualify a lead that is hot but unjudged, set a follow-up
 * when none is promised or it is late, record what the last call came to. Offered only where it applies; an old lead
 * with none of these gaps gets no suggestion rather than an invented one.
 */
export function suggestionsFor(lead: Lead, reasons: BriefReason[]): Suggestion[] {
  const because = (key: SuggestKey) => BECAUSE[key].map((k) => reasons.find((r) => r.key === k)).find(Boolean) ?? null
  const out: Suggestion[] = []

  if (!OPEN(lead)) return out
  if ((lead.status === 'new' || lead.status === 'contacted') && (lead.qualification_status ?? 'unqualified') === 'unqualified') out.push({ key: 'qualify', Icon: ShieldCheck, why: because('qualify') })
  if (!lead.next_follow_up_at || lead.is_overdue) out.push({ key: 'followup', Icon: CalendarClock, why: because('followup') })
  out.push({ key: 'outcome', Icon: ClipboardCheck, why: because('outcome') })

  return out
}

/** When a promise could fall: this evening (or in two hours when the evening has passed), tomorrow morning, in three days. */
export function dueChoices(now: Date): Record<'today' | 'tomorrow' | 'three', Date> {
  const at = (days: number, hour: number) => new Date(now.getFullYear(), now.getMonth(), now.getDate() + days, hour, 0, 0)
  const evening = at(0, 18)

  return { today: evening.getTime() > now.getTime() + 30 * 60_000 ? evening : new Date(now.getTime() + 2 * 3_600_000), tomorrow: at(1, 10), three: at(3, 10) }
}

const OUTCOME_CHOICES = ['contacted', 'no_answer', 'interested'] as const

export function LeadSuggest({ lead, reasons, onDone }: { lead: Lead; reasons: BriefReason[]; onDone?: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [open, setOpen] = useState<Suggestion | null>(null)
  const [due, setDue] = useState<'today' | 'tomorrow' | 'three'>('tomorrow')
  const [outcome, setOutcome] = useState<(typeof OUTCOME_CHOICES)[number]>('contacted')
  const suggestions = suggestionsFor(lead, reasons)

  const run = useMutation({
    mutationFn: async (s: Suggestion) => {
      const note = s.why?.text
      if (s.key === 'qualify') return changeLeadStatus(lead.id, 'qualified')
      if (s.key === 'followup') return apiPost('/follow-ups', { lead_id: lead.id, due_at: dueChoices(new Date())[due].toISOString(), note })

      return recordOutcome({ lead_id: lead.id, outcome, note })
    },
    onSuccess: () => {
      setOpen(null)
      toast(t('leadBrief.suggest.done'), 'success')
      for (const queryKey of [['lead', lead.id], ['leads'], ['dashboard'], ['follow-ups'], ['follow-up-counts'], ['work-next'], ['work-summary'], ['my-day'], ['my-day-risk']]) void queryClient.invalidateQueries({ queryKey })
      onDone?.()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (suggestions.length === 0) return null

  return (
    <div className="mb-3" data-testid="lead-suggest">
      <p className="t-caption mb-1.5">{t('leadBrief.suggest.title')}</p>
      <div className="flex flex-wrap gap-1.5">
        {suggestions.map((s) => (
          <Button key={s.key} size="sm" variant="secondary" icon={<s.Icon className="size-4" aria-hidden />} data-testid={`suggest-${s.key}`} onClick={() => setOpen(s)}>
            {t(`leadBrief.suggest.${s.key}.button`)}
          </Button>
        ))}
      </div>

      <Modal
        open={open !== null}
        onClose={() => setOpen(null)}
        title={open ? t(`leadBrief.suggest.${open.key}.title`) : ''}
        description={t('leadBrief.suggest.approval')}
        footer={(
          <>
            <Button variant="ghost" onClick={() => setOpen(null)}>{t('common.cancel')}</Button>
            <Button loading={run.isPending} data-testid="suggest-approve" onClick={() => open && run.mutate(open)}>{t('leadBrief.suggest.approve')}</Button>
          </>
        )}
      >
        {open && (
          <div className="space-y-3" data-testid="suggest-dialog">
            <p className="text-[0.9375rem]"><span className="font-semibold">{t('leadBrief.suggest.because')}</span> {open.why?.text ?? t('leadBrief.suggest.noReason')}</p>
            {open.key === 'followup' && (
              <OptionChips label={t('leadBrief.suggest.followup.when')} testId="suggest-due" value={due} onChange={(k) => setDue(k as typeof due)}
                options={(['today', 'tomorrow', 'three'] as const).map((k) => ({ key: k, label: t(`leadBrief.suggest.due.${k}`) }))} />
            )}
            {open.key === 'outcome' && (
              <OptionChips label={t('leadBrief.suggest.outcome.what')} testId="suggest-outcome" value={outcome} onChange={(k) => setOutcome(k as typeof outcome)}
                options={OUTCOME_CHOICES.map((k) => ({ key: k, label: t(`leadBrief.suggest.outcomes.${k}`) }))} />
            )}
          </div>
        )}
      </Modal>
    </div>
  )
}
