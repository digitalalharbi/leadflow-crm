import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { FlaskConical, MessageCircle, Trash2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Skeleton } from '@/components/ui'
import { Hint } from '@/components/boards/Hint'
import { clearWhatsappSimulation, fetchWhatsappInbound, fetchWhatsappMetrics, simulateWhatsapp } from '@/features/tracking'
import { useApiError } from '@/hooks/useApiError'
import { formatNumber } from '@/lib/format'
import { useUi } from '@/stores/ui'

/**
 * WhatsApp, as separate numbers: taps and visits come from the links; every message number comes only from messages that really
 * arrived. With no connection those read "—" (not measured), never 0; with only simulated messages they carry a test chip.
 */
export function WhatsappMetricsPanel({ days, linkId, canSimulate }: { days: number; linkId?: string; canSimulate: boolean }) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const { data, isLoading } = useQuery({ queryKey: ['tracking-wa-metrics', days, linkId], queryFn: () => fetchWhatsappMetrics(days, linkId) })
  const inbound = useQuery({ queryKey: ['tracking-wa-inbound'], queryFn: fetchWhatsappInbound, enabled: data !== undefined && data.availability !== 'unavailable' })
  const refresh = () => { void queryClient.invalidateQueries({ queryKey: ['tracking-wa-metrics'] }); void queryClient.invalidateQueries({ queryKey: ['tracking-wa-inbound'] }) }
  const simulate = useMutation({ mutationFn: () => simulateWhatsapp({ link_id: linkId, with_reference: 3, without_reference: 1 }), onSuccess: refresh, onError: (e) => toast(translateError(e), 'error') })
  const clear = useMutation({ mutationFn: clearWhatsappSimulation, onSuccess: refresh, onError: (e) => toast(translateError(e), 'error') })

  if (isLoading || !data) return <Skeleton className="h-28" />

  const unavailable = data.availability === 'unavailable'
  const num = (v: number | null | undefined) => (v === null || v === undefined ? '—' : formatNumber(v, i18n.language))
  const m = data.metrics
  const tiles: Array<[string, number | null | undefined]> = [
    ['clicks', data.link_clicks], ['visits', data.estimated_unique_visits], ['messages', m.inbound_messages], ['senders', m.unique_senders],
    ['conversations', m.new_conversations], ['verified', m.conversations?.verified], ['unattributed', m.conversations?.unattributed], ['leads', m.accepted_leads], ['replies', m.human_replies], ['qualified', m.qualified_leads], ['appointments', m.appointments],
  ]

  return (
    <section className="rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]" data-testid="wa-metrics" data-availability={data.availability}>
      <h3 className="mb-2 flex flex-wrap items-center gap-1.5 font-extrabold">
        <MessageCircle className="size-4" aria-hidden />{t('linkCentre.wam.title')}<Hint text={t('linkCentre.wam.tip')} />
        {unavailable && <span className="rounded-full bg-[var(--color-surface-muted)] px-2 py-0.5 text-[0.75rem] font-bold" data-testid="wa-unavailable">{t('linkCentre.wam.unavailable')}</span>}
        {data.availability === 'test' && <span className="rounded-full bg-[var(--color-warning-soft,var(--color-surface-muted))] px-2 py-0.5 text-[0.75rem] font-bold" data-testid="wa-test">{t('linkCentre.wam.test')}</span>}
      </h3>
      <dl className="flex flex-wrap gap-2">
        {tiles.map(([k, v]) => (
          <div key={k} className="min-w-0 flex-1 basis-[6.5rem] rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] px-2 py-1.5" data-testid={`wa-${k}`}>
            <dd className="text-[1.125rem] font-extrabold tabular-nums">{num(v)}</dd>
            <dt className="truncate text-[0.75rem] text-[var(--color-ink-subtle)]" title={t(`linkCentre.wam.${k}`)}>{t(`linkCentre.wam.${k}`)}</dt>
          </div>
        ))}
      </dl>
      {canSimulate && !linkId && data.availability !== 'connected' && (
        <div className="mt-2 flex flex-wrap gap-2">
          <Button size="sm" variant="secondary" icon={<FlaskConical className="size-4" />} loading={simulate.isPending} onClick={() => simulate.mutate()} data-testid="wa-simulate">{t('linkCentre.wam.simulate')}</Button>
          {data.availability === 'test' && <Button size="sm" variant="ghost" icon={<Trash2 className="size-4" />} loading={clear.isPending} onClick={() => clear.mutate()} data-testid="wa-clear">{t('linkCentre.wam.clear')}</Button>}
        </div>
      )}
      {(inbound.data?.messages.length ?? 0) > 0 && (
        <ul className="mt-2 space-y-1" data-testid="wa-inbound">
          {inbound.data?.messages.slice(0, 5).map((r, i) => (
            <li key={`${r.at}-${i}`} className="flex flex-wrap items-center gap-2 text-[0.875rem]">
              <span className="tabular-nums text-[var(--color-ink-subtle)]" dir="ltr">{new Date(r.at).toLocaleString(i18n.language)}</span>
              <span className="font-semibold">{t(`linkCentre.wam.status.${r.status}`)}</span>
              {r.link && <span className="truncate text-[var(--color-ink-subtle)]">{r.link.name}</span>}
              {r.is_test && <span className="rounded-full bg-[var(--color-surface-muted)] px-2 text-[0.75rem] font-bold">{t('linkCentre.wam.test')}</span>}
            </li>
          ))}
        </ul>
      )}
    </section>
  )
}
