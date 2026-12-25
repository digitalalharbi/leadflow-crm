import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Mail, MessageCircle, X } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, EmptyState, ErrorState, Skeleton } from '@/components/ui'
import { fetchAffectedLeads, fetchDelivery, type ChannelDelivery, type Reason } from '@/features/messaging'
import { formatNumber } from '@/lib/format'
import { EmailPerformance } from '@/components/communications/EmailPerformance'
import { ChoiceChips } from './ChoiceChips'
import { DeliveryChips } from './DeliveryChips'
import { FailureReason, FIX_LINK } from './FailureReason'
import { SenderHealth } from './SenderHealth'
import { can, useAuth } from '@/stores/auth'

const DAYS = [1, 7, 30, 90] as const

/**
 * What became of the messages sent. One card per channel: a bar for each step of the road (sent, delivered, read,
 * replied) with a dash where the provider gives no signal, then what failed, grouped by whose move it is; then each
 * saved message with its own figures.
 */
export function DeliveryBoard() {
  const { t, i18n } = useTranslation()
  const [days, setDays] = useState<number>(7)
  const [channel, setChannel] = useState<'' | 'whatsapp' | 'email'>('')
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['messaging-delivery', days, channel], queryFn: () => fetchDelivery(days, channel) })

  return (
    <div className="space-y-3" data-testid="delivery-board">
      <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
        <ChoiceChips label={t('messaging.period')} value={String(days)} onChange={(v) => setDays(Number(v))} options={DAYS.map((d) => ({ key: String(d), label: t(`messaging.days.${d}`) }))} testId="delivery-days" />
        <ChoiceChips label={t('messaging.channel')} value={channel} onChange={setChannel} tone="soft" options={[{ key: '', label: t('studio.all') }, { key: 'whatsapp', label: t('messaging.whatsapp') }, { key: 'email', label: t('messaging.email') }]} testId="delivery-channel" />
      </div>

      {channel !== 'whatsapp' && <EmailPerformance days={days} />}

      <SenderHealth />

      {isLoading ? (
        <Skeleton className="h-48" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <>
          <div className="grid gap-3 lg:grid-cols-2">
            {(['whatsapp', 'email'] as const).filter((c) => data.channels[c]).map((c) => (
              <ChannelCard key={c} channel={c} data={data.channels[c]!} days={days} />
            ))}
          </div>

          <Card>
            <CardBody className="space-y-2">
              <h2 className="t-card-title">{t('messaging.byTemplate')}</h2>
              {data.templates.length === 0 ? (
                <EmptyState title={t('messaging.noTemplates')} />
              ) : (
                <ul className="divide-y divide-[var(--color-line)]" data-testid="delivery-templates">
                  {data.templates.map((row) => {
                    const Icon = row.channel === 'email' ? Mail : MessageCircle

                    return (
                      <li key={row.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span className="flex min-w-0 items-center gap-2">
                          <Icon className="size-4 shrink-0 text-[var(--color-ink-subtle)]" aria-hidden />
                          <span className="min-w-0 truncate font-medium" title={row.name}>{row.name}</span>
                          <span className="t-caption tabular-nums">{formatNumber(row.total, i18n.language)}</span>
                        </span>
                        <DeliveryChips counts={row} />
                      </li>
                    )
                  })}
                </ul>
              )}
            </CardBody>
          </Card>
        </>
      )}
    </div>
  )
}

function ChannelCard({ channel, data, days }: { channel: 'whatsapp' | 'email'; data: ChannelDelivery; days: number }) {
  const { t, i18n } = useTranslation()
  const [open, setOpen] = useState<Reason | 'opt_out' | null>(null)
  // The names behind a number are customers' data: opening them needs the right to see leads.
  const canSeeLeads = can.has(useAuth((s) => s.user), 'leads.view')
  const Icon = channel === 'email' ? Mail : MessageCircle
  const steps = [
    { key: 'sent', value: data.sent },
    { key: 'delivered', value: data.delivered },
    { key: 'read', value: data.read },
    { key: 'replied', value: data.replied },
    { key: 'bounced', value: data.bounced ?? null },
    { key: 'opted_out', value: data.opted_out ?? null },
  ] as const

  return (
    <Card data-testid={`delivery-${channel}`}>
      <CardBody className="space-y-3">
        <div className="flex items-center justify-between gap-2">
          <h2 className="t-card-title flex items-center gap-2"><Icon className="size-4" aria-hidden />{t(`messaging.${channel}`)}</h2>
          <span className="t-caption tabular-nums">{formatNumber(data.total, i18n.language)}</span>
        </div>

        {data.total === 0 ? (
          <p className="t-caption" data-testid={`delivery-${channel}-empty`}>—</p>
        ) : (
          <ul className="space-y-1.5">
            {steps.map(({ key, value }) => (
              <li key={key} className="grid grid-cols-[5.5rem_minmax(0,1fr)_3rem] items-center gap-2 text-[0.875rem]" title={value === null ? (key === 'replied' && data.replies_blocker ? t(`messaging.repliesBlocker.${data.replies_blocker}`) : t('messaging.noSignal')) : undefined}>
                <span className="truncate text-[var(--color-ink-muted)]">{t(`messaging.metric.${key}`)}</span>
                <span className="h-2 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]">
                  {value !== null && <span className="block h-full rounded-full bg-[var(--brand)]" style={{ width: `${Math.min(100, (value / data.total) * 100)}%` }} />}
                </span>
                {key === 'opted_out' && value ? (
                  <button type="button" disabled={!canSeeLeads} onClick={() => setOpen(open === 'opt_out' ? null : 'opt_out')} className="text-end font-semibold tabular-nums underline decoration-dotted" data-testid={`delivery-${channel}-optout`}>{formatNumber(value, i18n.language)}</button>
                ) : (
                  <span className="text-end font-semibold tabular-nums">{value === null ? '—' : formatNumber(value, i18n.language)}</span>
                )}
              </li>
            ))}
          </ul>
        )}

        <div className="flex flex-wrap items-center gap-1.5 border-t border-[var(--color-line)] pt-2" data-testid={`delivery-${channel}-failures`}>
          {data.failures.length === 0 ? (
            <span className="t-caption">{t('messaging.noFailures')}</span>
          ) : (
            data.failures.map((f) => (
              <button key={f.group} type="button" disabled={!canSeeLeads} onClick={() => setOpen(open === f.group ? null : f.group)} aria-pressed={open === f.group} className="max-w-full rounded-full focus-visible:outline-2" data-testid={`open-${channel}-${f.group}`}>
                <FailureReason {...f} plain />
              </button>
            ))
          )}
          {data.simulated > 0 && <span className="t-caption" title={t('messaging.simulatedHint')}>{t('messaging.simulated', { n: data.simulated })}</span>}
        </div>
        {open && <AffectedLeads channel={channel} days={days} group={open} onClose={() => setOpen(null)} />}
      </CardBody>
    </Card>
  )
}

/** The people behind one number: a tap on the reason shows who, and each one opens their lead. */
function AffectedLeads({ channel, days, group, onClose }: { channel: 'whatsapp' | 'email'; days: number; group: Reason | 'opt_out'; onClose: () => void }) {
  const { t } = useTranslation()
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['messaging-delivery-leads', channel, days, group], queryFn: () => fetchAffectedLeads(days, channel, group) })
  const fix = group === 'opt_out' ? undefined : FIX_LINK[group]

  return (
    <div className="space-y-2 rounded-[var(--radius-control)] bg-[var(--color-chrome-fill)] p-2.5" data-testid={`affected-${channel}`}>
      <div className="flex items-center justify-between gap-2">
        <span className="t-caption font-semibold">{t(group === 'opt_out' ? 'messaging.metric.opted_out' : `messaging.reason.${group}`)}</span>
        <span className="flex items-center gap-2">
          {fix && <Link to={fix} className="t-caption font-semibold text-[var(--brand)]">{t('messaging.fixNow')}</Link>}
          <button type="button" onClick={onClose} aria-label={t('common.close')} className="rounded-full p-1"><X className="size-4" aria-hidden /></button>
        </span>
      </div>
      {isLoading ? <Skeleton className="h-10" /> : isError || !data ? <ErrorState onRetry={() => void refetch()} /> : data.leads.length === 0 ? (
        <span className="t-caption">—</span>
      ) : (
        <ul className="flex flex-wrap gap-1.5">
          {data.leads.map((lead) => (
            <li key={lead.id} className="min-w-0 max-w-full">
              <Link to={`/leads/${lead.id}`} title={lead.reason ?? lead.name ?? undefined} className="inline-block max-w-full truncate rounded-full bg-[var(--color-surface)] px-2.5 py-1 text-[0.8125rem] font-medium" data-testid="affected-lead">{lead.name || '—'}</Link>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
