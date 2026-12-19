import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Mail, MessageCircle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, EmptyState, ErrorState, Skeleton } from '@/components/ui'
import { fetchDelivery, type ChannelDelivery } from '@/features/messaging'
import { formatNumber } from '@/lib/format'
import { ChoiceChips } from './ChoiceChips'
import { DeliveryChips } from './DeliveryChips'
import { FailureReason } from './FailureReason'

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

      {isLoading ? (
        <Skeleton className="h-48" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <>
          <div className="grid gap-3 lg:grid-cols-2">
            {(['whatsapp', 'email'] as const).filter((c) => data.channels[c]).map((c) => (
              <ChannelCard key={c} channel={c} data={data.channels[c]!} />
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

function ChannelCard({ channel, data }: { channel: 'whatsapp' | 'email'; data: ChannelDelivery }) {
  const { t, i18n } = useTranslation()
  const Icon = channel === 'email' ? Mail : MessageCircle
  const steps = [
    { key: 'sent', value: data.sent },
    { key: 'delivered', value: data.delivered },
    { key: 'read', value: data.read },
    { key: 'replied', value: data.replied },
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
              <li key={key} className="grid grid-cols-[5.5rem_minmax(0,1fr)_3rem] items-center gap-2 text-[0.875rem]" title={value === null ? t('messaging.noSignal') : undefined}>
                <span className="truncate text-[var(--color-ink-muted)]">{t(`messaging.metric.${key}`)}</span>
                <span className="h-2 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]">
                  {value !== null && <span className="block h-full rounded-full bg-[var(--brand)]" style={{ width: `${Math.min(100, (value / data.total) * 100)}%` }} />}
                </span>
                <span className="text-end font-semibold tabular-nums">{value === null ? '—' : formatNumber(value, i18n.language)}</span>
              </li>
            ))}
          </ul>
        )}

        <div className="flex flex-wrap items-center gap-1.5 border-t border-[var(--color-line)] pt-2" data-testid={`delivery-${channel}-failures`}>
          {data.failures.length === 0 ? (
            <span className="t-caption">{t('messaging.noFailures')}</span>
          ) : (
            data.failures.map((f) => <FailureReason key={f.group} {...f} />)
          )}
          {data.simulated > 0 && <span className="t-caption" title={t('messaging.simulatedHint')}>{t('messaging.simulated', { n: data.simulated })}</span>}
        </div>
      </CardBody>
    </Card>
  )
}
