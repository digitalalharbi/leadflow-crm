import { useState } from 'react'
import { RefreshCw, Send } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilterChips } from '@/components/boards/FilterChips'
import { Button, Drawer, EmptyState, ErrorState, Skeleton } from '@/components/ui'
import { CATEGORY_COLOR, CATEGORY_FIX, bucketFailures, categoryOf, type FailureCategory } from '@/features/integrationCommand'
import type { HubFailure } from '@/features/integrationHub'
import { formatLastSeen } from '@/lib/format'

/**
 * Every failure, named by whose problem it is. The category chips at the top are the filter and the count in one; each row says what to do
 * about its category and retries only what can be retried safely. Reasons are the provider's words, never a payload.
 */
export function FailuresDrawer({ open, channel, channelNames, failures, loading, error, pending, onChannel, onClose, onRetry }: {
  open: boolean
  channel: string
  channelNames: Array<{ key: string; name: string }>
  failures: HubFailure[]
  loading: boolean
  error: boolean
  pending: boolean
  onChannel: (key: string) => void
  onClose: () => void
  onRetry: (ids: string[]) => void
}) {
  const { t, i18n } = useTranslation()
  const [category, setCategory] = useState('')
  const inChannel = failures.filter((f) => channel === '' || f.channel === channel)
  const visible = inChannel.filter((f) => category === '' || categoryOf(f) === category)
  const retryable = visible.filter((f) => f.retryable)

  return (
    <Drawer open={open} onClose={onClose} title={t('ihub.failures')} size="lg" testId="failures-drawer">
      <div className="space-y-2.5">
        <FilterChips label={t('icmd.channel')} allLabel={t('common.all')} value={channel} onChange={onChannel} testId="failures-channel"
          options={channelNames.filter((c) => failures.some((f) => f.channel === c.key)).map((c) => ({ key: c.key, label: c.name }))} />
        <FilterChips label={t('icmd.reason')} allLabel={t('common.all')} value={category} onChange={setCategory} testId="failures-group"
          options={bucketFailures(inChannel).map((b) => ({ key: b.category, label: `${t(`icmd.cat.${b.category}`)} · ${b.count}`, color: CATEGORY_COLOR[b.category] }))} />

        {retryable.length > 0 && (
          <Button size="sm" loading={pending} onClick={() => onRetry(retryable.map((f) => f.id))} icon={<RefreshCw className="size-3.5" />} data-testid="retry-all">
            {t('ihub.retryAll', { n: retryable.length })}
          </Button>
        )}

        {error ? <ErrorState message={t('automation.slow')} />
          : loading ? <Skeleton className="h-32" />
            : visible.length === 0 ? <EmptyState title={t('ihub.none')} />
              : (
                <ul className="space-y-1.5" data-testid="failures-list">
                  {visible.map((item) => {
                    const cat: FailureCategory = categoryOf(item)

                    return (
                      <li key={item.id} className="flex min-w-0 items-start gap-2 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-2" data-testid={`failure-${item.id}`} data-category={cat}>
                        <span aria-hidden className="mt-1 size-2.5 shrink-0 rounded-full" style={{ background: CATEGORY_COLOR[cat] }} />
                        <div className="min-w-0 flex-1">
                          <div className="flex min-w-0 items-center gap-1.5">
                            <span className="t-small truncate font-semibold">{t(`health.name.${item.channel}`, { defaultValue: item.channel })}</span>
                            <span className="shrink-0 rounded-full px-2 text-[0.8125rem] font-semibold" style={{ color: CATEGORY_COLOR[cat], background: `color-mix(in srgb, ${CATEGORY_COLOR[cat]} 12%, transparent)` }}>{t(`icmd.cat.${cat}`)}</span>
                            {item.count > 1 && <span className="t-caption shrink-0 tabular-nums">{t('ihub.count', { n: item.count })}</span>}
                          </div>
                          <p className="truncate text-[0.875rem] text-[var(--color-ink-muted)]" title={item.reason}>{item.reason || '—'}</p>
                          <p className="t-caption tabular-nums">{formatLastSeen(item.at, i18n.language)} · {t('ihub.attempts', { n: item.attempts })} · {t(`icmd.fix.${CATEGORY_FIX[cat]}`)}</p>
                        </div>
                        {item.retryable ? (
                          <Button size="sm" variant="outline" loading={pending} onClick={() => onRetry([item.id])} icon={<RefreshCw className="size-3.5" />} data-testid={`retry-${item.id}`}>
                            {t('ihub.retryOne')}
                          </Button>
                        ) : (
                          <span className="t-caption shrink-0 self-center" title={t(item.kind === 'inbound' ? 'ihub.sender' : 'ihub.manual')}><Send className="size-4" aria-hidden /></span>
                        )}
                      </li>
                    )
                  })}
                </ul>
              )}
      </div>
    </Drawer>
  )
}
