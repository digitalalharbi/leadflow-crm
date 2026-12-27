import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { ChevronLeft, ChevronRight, ExternalLink, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { DecisionCard, type ImpactStatus } from '@/components/ui'
import { Hint, OptionChips } from '@/components/boards'
import { useApiError } from '@/hooks/useApiError'
import { isExternal } from '@/lib/permissions'
import { useAuth } from '@/stores/auth'
import { fetchRecommendationImpact, fetchRecommendedActions, NEXT_STEP, SCOPE_KINDS, stepRecommendedAction, type ActionStep, type RecommendedAction } from '@/features/recommendedActions'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

/** Where an action stands on the question "did it work": not run, nothing to measure with, or the measured direction. */
function impactStatus(a: RecommendedAction): ImpactStatus {
  if (a.metric === null) return 'unknown'
  if (a.after === null) return 'pending'
  if (a.improved === true) return 'improved'
  if (a.improved === false) return 'worse'
  return a.baseline === a.after ? 'unchanged' : 'unknown'
}

/**
 * What to do about a signal, one decision card each: why, which action, who should do it, and what it changed on the
 * metric it was meant to move (before -> after, over the source, campaign or ad it was about). The scope is chosen with
 * chips, never a list. The server decides who may approve (a sensitive action waits for an admin or a manager); a
 * refusal is shown, never hidden. Nothing here sends, spends, grants or deletes.
 */
export function RecommendedActionList() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const translateError = useApiError()
  const user = useAuth((s) => s.user)
  const [scope, setScope] = useState('')
  const [view, setView] = useState('')
  // On a phone one decision is shown at a time (the rest are one press away), so four cards are not four screens.
  const [at, setAt] = useState(0)
  // The server answers only somebody who sees every lead and works here: a rep, a client or a broker does not ask.
  const allowed = user?.role !== 'sales' && !isExternal(user)
  const q = useQuery({ queryKey: ['recommended-actions'], queryFn: fetchRecommendedActions, enabled: allowed })
  const impact = useQuery({ queryKey: ['recommended-impact'], queryFn: fetchRecommendationImpact, enabled: allowed })
  const step = useMutation({
    mutationFn: ({ id, kind }: { id: string; kind: ActionStep }) => stepRecommendedAction(id, kind),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['recommended-actions'] })
      void queryClient.invalidateQueries({ queryKey: ['recommended-impact'] })
      // The screens that draw an action's subject (a campaign's advice and its measured effect) read the same decision.
      void queryClient.invalidateQueries({ queryKey: ['campaign-advice'] })
    },
  })

  const open = (q.data?.actions ?? []).filter((a) => a.status !== 'dismissed')
  // Only the scopes that exist in the list are offered, so no chip leads to an empty list.
  const present = SCOPE_KINDS.filter((k) => open.some((a) => a.scope_kind === k))
  const inScope = scope ? open.filter((a) => a.scope_kind === scope) : open
  // What became of them, counted over the very cards below so a chip's number is the cards it shows.
  const VIEWS: Record<string, (a: RecommendedAction) => boolean> = {
    taken: (a) => a.status === 'approved' || a.status === 'executed',
    done: (a) => a.status === 'executed',
    better: (a) => impactStatus(a) === 'improved',
    worse: (a) => impactStatus(a) === 'worse',
  }
  const items = view && VIEWS[view] ? inScope.filter(VIEWS[view]) : inScope

  if (open.length === 0) return null
  const here = Math.min(at, Math.max(0, items.length - 1))

  const num = (v: number) => formatNumber(v, i18n.language)
  const figure = (v: number | null) => (v === null ? null : num(v))
  const pct = impact.data?.impact.acceptance_pct
  const outcomes = Object.keys(VIEWS).map((k) => ({ key: k, label: `${t(`recommended.view.${k}`)} ${num(inScope.filter(VIEWS[k]).length)}` }))

  return (
    <div className="space-y-2" data-testid="recommended-actions">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="flex items-center gap-1 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]">
          {t('recommended.title')}<Hint text={t('recommended.hint')} />
        </p>
        <span className="inline-flex items-center gap-1" data-testid="recommended-acceptance" title={t('recommended.view.acceptance')} aria-label={t('recommended.view.acceptance')}>
          <span className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]" dir="ltr">{pct === null || pct === undefined ? '—' : `${num(pct)}%`}</span>
        </span>
        <OptionChips label={t('recommended.view.label')} testId="recommended-view" value={view} onChange={(k) => setView(k === view ? '' : k)} options={outcomes} className="w-full" />
        {present.length > 0 && (
          <OptionChips
            label={t('recommended.scope.label')}
            testId="recommended-scope"
            value={scope}
            onChange={(k) => setScope(k === scope ? '' : k)}
            options={[{ key: '', label: t('recommended.scope.all') }, ...present.map((k) => ({ key: k, label: t(`recommended.scope.${k}`) }))]}
          />
        )}
      </div>
      {items.length > 1 && (
        <div className="flex items-center justify-between gap-2 sm:hidden" data-testid="recommended-pager">
          <button type="button" className="chrome-circle !size-9" aria-label={t('common.previous')} disabled={here === 0} onClick={() => setAt(here - 1)} data-testid="recommended-prev"><ChevronRight className="size-4 rtl:rotate-0 ltr:rotate-180" aria-hidden /></button>
          <span className="text-[0.875rem] font-semibold tabular-nums" dir="ltr">{here + 1} / {items.length}</span>
          <button type="button" className="chrome-circle !size-9" aria-label={t('common.next')} disabled={here >= items.length - 1} onClick={() => setAt(here + 1)} data-testid="recommended-next"><ChevronLeft className="size-4 rtl:rotate-0 ltr:rotate-180" aria-hidden /></button>
        </div>
      )}
      <div className="grid gap-2 sm:grid-cols-2">
        {items.map((a, index) => {
          const next = NEXT_STEP[a.status]
          const subject = a.scope_kind && a.scope_ref ? `${t(`recommended.scope.${a.scope_kind}`)}: ${a.scope_ref}` : null

          return (
            <div key={a.id} className={cn('min-w-0', index !== here && 'max-sm:hidden')}>
            <DecisionCard
              testId={`recommended-${a.id}`}
              compact
              title={t(`recommended.action.${a.action}`, { defaultValue: a.action })}
              severity={a.sensitive ? 'high' : undefined}
              what={(
                <span className="flex min-w-0 items-start gap-2">
                  <span className="min-w-0 flex-1">{a.reason}{a.why && (
                    <span className="mt-1 flex min-w-0 flex-wrap items-center gap-1.5" data-testid={`recommended-why-${a.id}`}>
                      {a.why.confidence && <span className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem] font-semibold text-[var(--color-ink-muted)]" data-confidence={a.why.confidence} title={a.why.period ? `${a.why.period.from} → ${a.why.period.to}` : undefined}>{t(`recommended.why.confidence.${a.why.confidence}`)}</span>}
                      {a.why.evidence?.observed != null && <span className="text-[0.8125rem] font-semibold" dir="ltr">{num(a.why.evidence.observed)}{a.why.evidence.expected != null ? ` / ${num(a.why.evidence.expected)}` : ''}</span>}
                      {a.why.link && <Link to={a.why.link} className="pressable inline-flex items-center text-[var(--brand)]" aria-label={t('recommended.why.open')} title={t('recommended.why.open')} data-testid={`recommended-why-link-${a.id}`}><ExternalLink className="size-3.5" aria-hidden /></Link>}
                    </span>
                  )}{subject && <span className="block truncate text-[0.8125rem] text-[var(--color-ink-muted)]" title={subject}>{subject}</span>}</span>
                  {a.status === 'proposed' && (
                    <button type="button" className="pressable inline-flex shrink-0 items-center text-[var(--color-ink-muted)]" aria-label={t('recommended.step.dismiss')} title={t('recommended.step.dismiss')} data-testid={`recommended-dismiss-${a.id}`} onClick={() => step.mutate({ id: a.id, kind: 'dismiss' })}>
                      <X className="size-4" aria-hidden />
                    </button>
                  )}
                </span>
              )}
              owner={a.owner_role ? t(`roles.${a.owner_role}`, { defaultValue: a.owner_role }) : null}
              action={next ? { label: t(`recommended.step.${next}`), onRun: () => step.mutate({ id: a.id, kind: next }), disabled: step.isPending } : undefined}
              // A figure appears once there is one to compare; a proposal or a channel fix with no metric shows no empty chip.
              impact={a.baseline === null ? undefined : { before: figure(a.baseline), after: figure(a.after), status: impactStatus(a) }}
            />
            </div>
          )
        })}
      </div>
      {step.isError && <p role="alert" className="text-[0.8125rem] text-[var(--color-danger)]" data-testid="recommended-error">{translateError(step.error)}</p>}
    </div>
  )
}
