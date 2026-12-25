import { useMutation, useQuery } from '@tanstack/react-query'
import { Check, HelpCircle, MailCheck, RefreshCw, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Skeleton } from '@/components/ui'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { can, useAuth } from '@/stores/auth'
import { fetchSenderDomain, sendTestToMyself, type RecordState } from '@/features/messaging'

const RECORDS = ['spf', 'dkim', 'dmarc'] as const

/**
 * Whether the mail leaves from a domain receivers trust: three marks (SPF, DKIM, DMARC) read from DNS on the server,
 * and a button that sends one test message to the signed-in person only. A state the server could not read is a dash
 * with a reason in the tooltip — never a red mark for a record nobody proved missing.
 */
export function SenderHealth() {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const editable = can.editMessages(useAuth((s) => s.user))
  const { data, isLoading, isError, refetch, isFetching } = useQuery({ queryKey: ['messaging-sender-domain'], queryFn: fetchSenderDomain, staleTime: 60_000, retry: false })
  const test = useMutation({
    mutationFn: sendTestToMyself,
    onSuccess: (r) => toast(t(r.simulated ? 'messaging.sender.testSimulated' : 'messaging.sender.testSent', { to: r.sent_to }), r.simulated ? 'info' : 'success'),
    onError: (e) => toast(translateError(e), 'error'),
  })

  if (isLoading) return <Skeleton className="h-16" />

  const unread = !data || data.state === 'unchecked' || data.state === 'unreachable'
  const why = isError || !data ? t('messaging.sender.failed') : data.state === 'unreachable' ? t('messaging.sender.unreachable') : data.reason === 'shared_domain' ? t('messaging.sender.shared') : data.reason === 'no_sender' ? t('messaging.sender.none') : undefined

  return (
    <div data-testid="sender-health" className="flex min-w-0 flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-[var(--radius-card)] border border-[var(--color-border)] bg-[var(--color-surface-raised)] px-[var(--row-px)] py-1">
        <div className="flex min-w-0 flex-wrap items-center gap-2">
          <MailCheck className="size-4 shrink-0 text-[var(--color-ink-subtle)]" aria-hidden />
          <span className="min-w-0 truncate font-semibold" dir="ltr" title={data?.address ?? undefined} data-testid="sender-domain">{data?.domain ?? '—'}</span>
          {unread && (
            <span title={why} className="inline-flex items-center text-[var(--color-ink-subtle)]" data-testid="sender-unread"><HelpCircle className="size-4" aria-label={why} /></span>
          )}
          {RECORDS.map((key) => <RecordMark key={key} name={key} state={unread ? null : (data?.records?.[key] ?? 'unknown')} />)}
        </div>
        <div className="flex items-center gap-1.5">
          <Button variant="ghost" size="sm" onClick={() => void refetch()} loading={isFetching} aria-label={t('messaging.sender.recheck')} title={t('messaging.sender.recheck')}><RefreshCw className="size-4" aria-hidden /></Button>
          <Button variant="secondary" size="sm" onClick={() => test.mutate()} disabled={!editable} loading={test.isPending} title={editable ? t('messaging.sender.testHint') : t('studio.readOnly')} data-testid="sender-test">{t('messaging.sender.test')}</Button>
        </div>
    </div>
  )
}

function RecordMark({ name, state }: { name: string; state: RecordState | null }) {
  const { t } = useTranslation()
  const good = state === 'ok'
  const bad = state === 'missing' || state === 'error'
  const tone = good ? 'var(--color-success)' : bad ? 'var(--color-danger)' : 'var(--color-ink-subtle)'
  const Icon = good ? Check : bad ? X : HelpCircle

  return (
    <span
      title={t(`messaging.sender.state.${state ?? 'unknown'}`)}
      className="inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-[0.8125rem] font-semibold"
      style={{ color: `color-mix(in srgb, ${tone} 85%, var(--color-ink))`, background: `color-mix(in srgb, ${tone} 13%, transparent)` }}
      data-testid={`record-${name}`}
      data-state={state ?? 'none'}
    >
      <Icon className="size-3.5" aria-hidden />
      <span dir="ltr">{name.toUpperCase()}</span>
    </span>
  )
}
