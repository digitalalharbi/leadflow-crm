import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Ban, Check, CircleDashed, Eye, Link2, RotateCcw, ShieldAlert, ShieldCheck } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody, Drawer, PendingBlock } from '@/components/ui'
import { platformColor } from '@/components/charts'
import { FilterChips } from '@/components/boards/FilterChips'
import { Hint } from '@/components/boards/Hint'
import { apiPost } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatRelative } from '@/lib/format'
import { cn } from '@/lib/cn'
import {
  LEDGER_STATUSES, OUTCOME_EVENTS, STATUS_TONE, capabilitiesQuery, ledgerDetailQuery, ledgerQuery,
  type CapabilityRow, type LedgerItem, type OutcomeState,
} from '@/features/outcomeLedger'

const STATE_STYLE: Record<OutcomeState, string> = {
  supported: 'bg-[var(--color-status-won)]',
  conditional: 'bg-[var(--color-warning)]',
  unverified: 'bg-[var(--color-chrome-fill)] ring-1 ring-inset ring-[var(--color-ink-subtle)]',
  unsupported: 'bg-[var(--color-danger)] opacity-40',
}

/**
 * The ledger of sales outcomes that go back to the ad platforms: what each platform is allowed to hear (a
 * platform by event board, the unconfirmed ones drawn hollow), whether sending is switched on, and every outcome
 * with its status — a click opens exactly what a send would contain and what the platform answered.
 */
export function OutcomeLedger() {
  const { t } = useTranslation()
  const [status, setStatus] = useState('')
  const [platform, setPlatform] = useState('')
  const [open, setOpen] = useState<string | null>(null)
  const caps = useQuery(capabilitiesQuery)
  const list = useQuery(ledgerQuery(status, platform))

  return (
    <section data-testid="outcome-ledger">
      <h2 className="t-card-title mb-2 flex items-center gap-1.5 px-1">
        <ShieldCheck className="size-4 text-[var(--brand)]" aria-hidden />
        {t('outcomeLedger.title')}
        <Hint text={t('outcomeLedger.hint')} />
      </h2>
      <Card>
        <CardBody className="space-y-3">
          {!caps.data ? <PendingBlock className="h-24" failed={caps.isError} onRetry={() => void caps.refetch()} /> : <CapabilityBoard rows={caps.data} />}

          <FilterChips
            label={t('outcomeLedger.status')}
            allLabel={t('outcomeLedger.all')}
            testId="ledger-status"
            value={status}
            onChange={setStatus}
            options={LEDGER_STATUSES.map((s) => ({ key: s, label: `${t(`outcomeLedger.statusName.${s}`)}${list.data?.totals[s] ? ` ${list.data.totals[s]}` : ''}`, color: STATUS_TONE[s] }))}
          />
          {caps.data && (
            <FilterChips
              label={t('outcomeLedger.platform')}
              allLabel={t('outcomeLedger.all')}
              testId="ledger-platform"
              value={platform}
              onChange={setPlatform}
              options={caps.data.map((c) => ({ key: c.platform, label: t(`platforms.${c.platform}`), color: platformColor(c.platform) }))}
            />
          )}

          {!list.data ? <PendingBlock className="h-32" failed={list.isError} onRetry={() => void list.refetch()} /> : list.data.items.length === 0 ? (
            <p className="py-4 text-center text-[0.9375rem] text-[var(--color-ink-muted)]" data-testid="ledger-empty">{t('outcomeLedger.empty')}</p>
          ) : (
            <ul className="divide-y divide-[var(--color-line)]" data-testid="ledger-list">
              {list.data.items.map((item) => <LedgerRow key={item.event_id} item={item} onOpen={() => setOpen(item.event_id)} />)}
            </ul>
          )}
        </CardBody>
      </Card>
      {open && <LedgerDrawer eventId={open} onClose={() => setOpen(null)} />}
    </section>
  )
}

function CapabilityBoard({ rows }: { rows: CapabilityRow[] }) {
  const { t } = useTranslation()

  return (
    <div className="space-y-1.5" data-testid="capability-board">
      {rows.map((row) => (
        <div key={row.platform} className="grid grid-cols-12 items-center gap-2" data-testid={`capability-${row.platform}`} data-approved={row.approved}>
          <span className="col-span-4 flex min-w-0 items-center gap-2 text-[0.9375rem] font-medium">
            <span className="size-2.5 shrink-0 rounded-full" style={{ background: platformColor(row.platform) }} aria-hidden />
            <span className="truncate" title={t(`platforms.${row.platform}`)}>{t(`platforms.${row.platform}`)}</span>
          </span>
          <span className="col-span-5 flex gap-1" role="list">
            {OUTCOME_EVENTS.map((e) => (
              <span key={e} role="listitem" data-state={row.events[e]} title={`${t(`outcomeLedger.event.${e}`)}: ${t(`outcomeLedger.state.${row.events[e]}`)}`} className={cn('h-2 flex-1 rounded-full', STATE_STYLE[row.events[e]])} />
            ))}
          </span>
          <span className="col-span-3 flex justify-end">
            <span
              title={row.approved ? t('outcomeLedger.approvedHint') : t('outcomeLedger.awaitingHint')}
              className={cn('inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[0.8125rem] font-medium', row.approved ? 'bg-[var(--color-status-won)]/15 text-[var(--color-status-won)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}
            >
              {row.approved ? <Check className="size-3" aria-hidden /> : <Ban className="size-3" aria-hidden />}
              {row.approved ? t('outcomeLedger.on') : t('outcomeLedger.off')}
            </span>
          </span>
        </div>
      ))}
    </div>
  )
}

function LedgerRow({ item, onOpen }: { item: LedgerItem; onOpen: () => void }) {
  const { t, i18n } = useTranslation()

  return (
    <li>
      <button type="button" onClick={onOpen} data-testid={`ledger-row-${item.event_id}`} data-status={item.status} className="pressable flex w-full min-w-0 items-center gap-2 py-2 text-start">
        <span className="size-2.5 shrink-0 rounded-full" style={{ background: platformColor(item.platform) }} aria-hidden />
        <span className="shrink-0 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] font-medium">{t(`outcomeLedger.event.${item.event}`)}</span>
        <span className="min-w-0 flex-1 truncate text-[0.9375rem]" title={item.lead?.name ?? undefined}>{item.lead?.name ?? '—'}</span>
        <span className="inline-flex shrink-0 items-center gap-1 text-[0.8125rem]" style={{ color: STATUS_TONE[item.status] }}>
          {item.status === 'sent' ? <Check className="size-3.5" aria-hidden /> : item.status === 'blocked_consent' ? <ShieldAlert className="size-3.5" aria-hidden /> : <CircleDashed className="size-3.5" aria-hidden />}
          {t(`outcomeLedger.statusName.${item.status}`, { defaultValue: item.status })}
        </span>
        <span className="hidden shrink-0 text-[0.8125rem] text-[var(--color-ink-subtle)] sm:inline">{item.occurred_at ? formatRelative(item.occurred_at, i18n.language) : '—'}</span>
        <Eye className="size-4 shrink-0 text-[var(--color-ink-subtle)]" aria-hidden />
      </button>
    </li>
  )
}

function LedgerDrawer({ eventId, onClose }: { eventId: string; onClose: () => void }) {
  const { t, i18n } = useTranslation()
  const client = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const detail = useQuery(ledgerDetailQuery(eventId))

  const retry = useMutation({
    mutationFn: () => apiPost(`/conversions/ledger/${eventId}/retry`),
    onSuccess: () => {
      toast(t('outcomeLedger.queued'), 'success')
      void client.invalidateQueries({ queryKey: ['conversion-ledger'] })
    },
    onError: (caught) => {
      toast(translateError(caught), 'error')
      void client.invalidateQueries({ queryKey: ['conversion-ledger'] })
    },
  })

  const d = detail.data
  const retryable = d && !['sent', 'sending'].includes(d.item.status)

  return (
    <Drawer
      open
      onClose={onClose}
      testId="ledger-drawer"
      title={d ? `${t(`outcomeLedger.event.${d.item.event}`)} · ${t(`platforms.${d.item.platform}`)}` : t('outcomeLedger.title')}
      footer={retryable ? (
        <Button onClick={() => retry.mutate()} disabled={retry.isPending} data-testid="ledger-retry">
          <RotateCcw className="size-4" aria-hidden />
          {t('outcomeLedger.retry')}
        </Button>
      ) : undefined}
    >
      {!d ? <PendingBlock className="h-40" failed={detail.isError} onRetry={() => void detail.refetch()} /> : (
        <div className="space-y-4">
          <section data-testid="ledger-preview">
            <h3 className="t-caption mb-1 flex items-center gap-1"><Link2 className="size-3.5" aria-hidden />{t('outcomeLedger.preview')}</h3>
            <dl className="grid grid-cols-2 gap-x-3 gap-y-1 text-[0.9375rem]">
              <dt className="text-[var(--color-ink-muted)]">{t('outcomeLedger.eventName')}</dt><dd className="truncate" title={d.preview.event_name}>{d.preview.event_name}</dd>
              <dt className="text-[var(--color-ink-muted)]">{t('outcomeLedger.identifiers')}</dt><dd>{d.preview.identifiers.length ? d.preview.identifiers.map((k) => t(`outcomeLedger.identifier.${k}`, { defaultValue: k })).join('، ') : '—'}</dd>
              <dt className="text-[var(--color-ink-muted)]">{t('outcomeLedger.value')}</dt>
              <dd>{d.preview.value ? `${d.preview.value} ${d.preview.currency}` : '—'}{d.preview.value_basis === 'estimated' && <span className="ms-1 text-[var(--color-warning)]" title={t('outcomeLedger.estimatedHint')}>{t('outcomeLedger.estimated')}</span>}</dd>
              <dt className="text-[var(--color-ink-muted)]">{t('outcomeLedger.consent')}</dt><dd>{t(`outcomeLedger.consentState.${d.preview.consent_state}`)}</dd>
              <dt className="text-[var(--color-ink-muted)]">{t('outcomeLedger.capability')}</dt><dd>{t(`outcomeLedger.state.${d.preview.capability}`)}</dd>
            </dl>
            <p className={cn('mt-2 rounded-lg px-2 py-1 text-[0.875rem]', d.preview.would_send ? 'bg-[var(--color-status-won)]/15' : 'bg-[var(--color-chrome-fill)]')} data-testid="ledger-verdict">
              {d.preview.would_send ? t('outcomeLedger.wouldSend') : t(`outcomeLedger.reason.${d.preview.held_because ?? 'unknown'}`, { defaultValue: t('outcomeLedger.reason.unknown') })}
            </p>
          </section>
          <section data-testid="ledger-attempts">
            <h3 className="t-caption mb-1">{t('outcomeLedger.responses')}</h3>
            {d.attempts.length === 0 ? <p className="text-[0.9375rem] text-[var(--color-ink-muted)]">{t('outcomeLedger.noAttempts')}</p> : (
              <ul className="space-y-1">
                {d.attempts.map((a, i) => (
                  <li key={i} className="flex min-w-0 items-center gap-2 text-[0.875rem]">
                    <span className={cn('shrink-0 rounded-full px-2 py-0.5 font-medium', a.outcome === 'accepted' ? 'bg-[var(--color-status-won)]/15 text-[var(--color-status-won)]' : 'bg-[var(--color-danger)]/10 text-[var(--color-danger)]')}>{t(`outcomeLedger.attempt.${a.outcome}`)}</span>
                    {a.http_status && <span className="shrink-0 tabular-nums text-[var(--color-ink-muted)]">{a.http_status}</span>}
                    <span className="min-w-0 flex-1 truncate text-[var(--color-ink-muted)]" title={a.response ?? a.reason ?? undefined}>{a.response ?? (a.reason ? t(`outcomeLedger.reason.${a.reason}`, { defaultValue: a.reason }) : '')}</span>
                    <span className="shrink-0 text-[var(--color-ink-subtle)]">{formatRelative(a.at, i18n.language)}</span>
                  </li>
                ))}
              </ul>
            )}
          </section>
        </div>
      )}
    </Drawer>
  )
}
