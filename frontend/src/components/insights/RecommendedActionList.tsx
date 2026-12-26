import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Gauge, Play, ShieldAlert, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow } from '@/components/ui'
import { ChangePill, Hint } from '@/components/boards'
import { useApiError } from '@/hooks/useApiError'
import { isExternal } from '@/lib/permissions'
import { useAuth } from '@/stores/auth'
import { fetchRecommendedActions, NEXT_STEP, stepRecommendedAction, type ActionStep, type RecommendedAction } from '@/features/recommendedActions'
import { formatNumber } from '@/lib/format'

const STEP_ICON = { approve: Check, execute: Play, measure: Gauge, dismiss: X } as const

/**
 * What to do about a signal: why, which action, who should do it, and what it changed. One row each, the next step
 * as the one button, the figure as before -> after on the metric the action is meant to move. The server decides who
 * may approve (a sensitive action waits for an admin or a manager); a refusal is shown, never hidden. Nothing here
 * sends, spends, grants or deletes.
 */
export function RecommendedActionList() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const translateError = useApiError()
  const user = useAuth((s) => s.user)
  // The server answers only somebody who sees every lead and works here: a rep, a client or a broker does not ask.
  const allowed = user?.role !== 'sales' && !isExternal(user)
  const q = useQuery({ queryKey: ['recommended-actions'], queryFn: fetchRecommendedActions, enabled: allowed })
  const step = useMutation({
    mutationFn: ({ id, kind }: { id: string; kind: ActionStep }) => stepRecommendedAction(id, kind),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['recommended-actions'] })
      // The screens that draw an action's subject (a campaign's advice and its measured effect) read the same decision.
      void queryClient.invalidateQueries({ queryKey: ['campaign-advice'] })
    },
  })

  const items = (q.data?.actions ?? []).filter((a) => a.status !== 'dismissed')

  if (items.length === 0) return null

  const num = (v: number) => formatNumber(v, i18n.language)
  const figure = (a: RecommendedAction) => (a.baseline === null ? '—' : a.after === null ? num(a.baseline) : `${num(a.baseline)} › ${num(a.after)}`)

  return (
    <div className="space-y-1" data-testid="recommended-actions">
      <p className="flex items-center gap-1 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]">
        {t('recommended.title')}<Hint text={t('recommended.hint')} />
      </p>
      <CompactList>
        {items.map((a) => {
          const next = NEXT_STEP[a.status]
          const Icon = next ? STEP_ICON[next] : Check
          const delta = a.baseline !== null && a.after !== null && a.baseline > 0 ? ((a.after - a.baseline) / a.baseline) * 100 : null

          return (
            <CompactRow
              key={a.id}
              testId={`recommended-${a.id}`}
              icon={a.sensitive ? ShieldAlert : undefined}
              mark={t(`recommended.status.${a.status}`)}
              tone={a.status === 'executed' ? 'good' : a.sensitive ? 'warn' : 'neutral'}
              title={t(`recommended.action.${a.action}`, { defaultValue: a.action })}
              subtitle={`${a.reason}${a.owner_role ? ` · ${t(`roles.${a.owner_role}`, { defaultValue: a.owner_role })}` : ''}`}
              figure={figure(a)}
              action={(
                <span className="inline-flex items-center gap-1.5">
                  {a.after !== null && <ChangePill change={delta} invert />}
                  {next && (
                    <button type="button" className="pressable inline-flex items-center gap-1 text-[0.8125rem] font-semibold text-[var(--brand)]" disabled={step.isPending} data-testid={`recommended-${next}-${a.id}`} onClick={() => step.mutate({ id: a.id, kind: next })}>
                      <Icon className="size-4" aria-hidden />{t(`recommended.step.${next}`)}
                    </button>
                  )}
                  {a.status === 'proposed' && (
                    <button type="button" className="pressable inline-flex items-center text-[var(--color-ink-muted)]" aria-label={t('recommended.step.dismiss')} title={t('recommended.step.dismiss')} data-testid={`recommended-dismiss-${a.id}`} onClick={() => step.mutate({ id: a.id, kind: 'dismiss' })}>
                      <X className="size-4" aria-hidden />
                    </button>
                  )}
                </span>
              )}
            />
          )
        })}
      </CompactList>
      {step.isError && <p role="alert" className="text-[0.8125rem] text-[var(--color-danger)]" data-testid="recommended-error">{translateError(step.error)}</p>}
    </div>
  )
}
