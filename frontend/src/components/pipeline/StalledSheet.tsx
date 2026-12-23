import { Clock3, MessageCircle, Phone } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Modal } from '@/components/ui'
import { nudgeLead, type ForecastStageData } from '@/features/pipelineForecast'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatCompact, telLink, whatsappLink } from '@/lib/format'

/** When a one-tap nudge falls due, in the person's own clock. */
export function nudgeTimes(now = new Date()): { key: 'hour' | 'evening' | 'tomorrow'; at: Date }[] {
  const hour = new Date(now.getTime() + 60 * 60 * 1000)
  const evening = new Date(now)
  evening.setHours(18, 0, 0, 0)
  const tomorrow = new Date(now)
  tomorrow.setDate(tomorrow.getDate() + 1)
  tomorrow.setHours(9, 0, 0, 0)

  return [
    { key: 'hour' as const, at: hour },
    ...(evening.getTime() > hour.getTime() + 30 * 60 * 1000 ? [{ key: 'evening' as const, at: evening }] : []),
    { key: 'tomorrow' as const, at: tomorrow },
  ]
}

/**
 * The leads of one stage that have gone quiet, longest first, each with the next move one tap away:
 * call, WhatsApp, or put a follow-up on the clock (which also takes the lead out of "stalled").
 * The list is the first few of the count on the column; "all of them" opens the Leads list that count came from.
 */
export function StalledSheet({ stage, currency, days, onClose }: {
  stage: ForecastStageData | null
  currency: string
  days: number
  onClose: () => void
}) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const nudge = useMutation({
    mutationFn: ({ id, at }: { id: string; at: Date }) => nudgeLead(id, at),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['pipeline'] })
      void queryClient.invalidateQueries({ queryKey: ['leads'] })
      void queryClient.invalidateQueries({ queryKey: ['follow-ups'] })
      toast(t('pipelineForecast.nudged'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const times = nudgeTimes()

  return (
    <Modal
      open={Boolean(stage)}
      onClose={onClose}
      size="md"
      title={stage ? `${t(`status.${stage.status}`)} · ${t('pipelineForecast.stalledCount', { count: stage.stalled })}` : ''}
      description={t('pipelineForecast.stalledAfter', { count: days })}
    >
      <ul className="space-y-2" data-testid="stalled-sheet">
        {stage?.stalled_leads.map((lead) => {
          const wa = whatsappLink(lead.whatsapp)
          const tel = telLink(lead.phone)

          return (
            <li key={lead.id} data-testid={`stalled-lead-${lead.id}`} className="rounded-[var(--radius-control)] border border-[var(--color-line)] p-2.5">
              <div className="flex items-center justify-between gap-2">
                <Link to={`/leads/${lead.id}`} className="min-w-0 flex-1 truncate text-[0.9375rem] font-medium hover:text-[var(--brand)]" title={lead.name}>{lead.name}</Link>
                <span className="inline-flex shrink-0 items-center gap-1 text-[0.8125rem] text-[var(--color-status-lost)]">
                  <Clock3 className="size-3.5" aria-hidden />
                  {t('pipelineForecast.idle', { count: lead.idle_days })}
                </span>
              </div>
              {(lead.assignee || lead.expected_value !== null) && (
                <p className="mt-0.5 truncate text-[0.8125rem] text-[var(--color-ink-subtle)]">
                  {lead.assignee}
                  {lead.assignee && lead.expected_value !== null && ' · '}
                  {lead.expected_value !== null && <span dir="ltr">{formatCompact(lead.expected_value, i18n.language)} {currency}</span>}
                </p>
              )}
              <div className="mt-2 flex flex-wrap items-center gap-1.5">
                {tel && (
                  <a href={tel} aria-label={t('pipelineForecast.call')} className="pressable grid size-9 place-items-center rounded-full bg-[var(--color-chrome-fill)]"><Phone className="size-4" aria-hidden /></a>
                )}
                {wa && (
                  <a href={wa} target="_blank" rel="noreferrer" aria-label={t('pipelineForecast.whatsapp')} className="pressable grid size-9 place-items-center rounded-full bg-[var(--color-chrome-fill)]"><MessageCircle className="size-4" aria-hidden /></a>
                )}
                <span className="mx-0.5 h-5 w-px bg-[var(--color-line)]" aria-hidden />
                {times.map((time) => (
                  <button
                    key={time.key}
                    type="button"
                    disabled={nudge.isPending}
                    data-testid={`nudge-${time.key}-${lead.id}`}
                    onClick={() => nudge.mutate({ id: lead.id, at: time.at })}
                    className="pressable min-h-9 rounded-full bg-[var(--brand-soft)] px-3 text-[0.875rem] font-medium text-[var(--brand)]"
                  >
                    {t(`pipelineForecast.nudge.${time.key}`)}
                  </button>
                ))}
              </div>
            </li>
          )
        })}
      </ul>
      {stage && stage.stalled > stage.stalled_leads.length && (
        <Link to={`/leads?status[]=${stage.status}&stalled=1`} onClick={onClose} className="mt-3 inline-block rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.875rem] font-semibold" data-testid="stalled-all">
          {t('pipelineForecast.allStalled', { count: stage.stalled })}
        </Link>
      )}
    </Modal>
  )
}
