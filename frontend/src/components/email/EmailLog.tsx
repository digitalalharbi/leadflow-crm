import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Badge, Button, EmptyState, Skeleton, SmartTable, type SmartColumn } from '@/components/ui'
import { fetchEmailLog, type LoggedEmail } from '@/features/emailStudio'
import { formatDateTime } from '@/lib/format'

const TONE = { pending: 'warning', sent: 'info', delivered: 'info', read: 'success', failed: 'danger' } as const

/** Every email to a customer and what became of it: waiting, sent, opened or failed, with the reason. */
export function EmailLog() {
  const { t } = useTranslation()
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const { data, isLoading } = useQuery({
    queryKey: ['email-log', status, page],
    queryFn: () => fetchEmailLog(status, page),
    refetchInterval: 30_000,
  })

  const choose = (next: string) => {
    setStatus(next)
    setPage(1)
  }

  const columns: SmartColumn<LoggedEmail>[] = [
    {
      key: 'subject', label: t('studio.logCols.subject'),
      render: (m) => (
        <span className="block min-w-0">
          <span className="block truncate font-medium" title={m.subject ?? undefined}>{m.subject ?? '—'}</span>
          {m.failure_reason && <span className="block truncate text-[0.8125rem] text-[var(--color-status-lost)]" title={m.failure_reason}>{m.failure_reason}</span>}
        </span>
      ),
    },
    {
      key: 'to', label: t('studio.logCols.to'), hideBelow: 'sm',
      render: (m) => (
        <span className="block min-w-0 truncate" title={`${m.lead_name ?? '—'} · ${m.to ?? '—'}`}>
          {m.lead_id ? <Link className="underline" to={`/leads/${m.lead_id}`}>{m.lead_name ?? '—'}</Link> : (m.lead_name ?? '—')}
          {' · '}<span dir="ltr">{m.to ?? '—'}</span>
        </span>
      ),
    },
    { key: 'when', label: t('studio.logCols.when'), hideBelow: 'md', sort: (m) => whenOf(m), render: (m) => <span className="tabular">{formatDateTime(whenOf(m))}</span> },
    { key: 'status', label: t('studio.logCols.status'), sort: (m) => m.status, render: (m) => <Badge tone={TONE[m.status]}>{t(`studio.status.${m.status}`)}</Badge> },
  ]

  return (
    <div className="space-y-2">
      <div className="flex flex-wrap gap-2">
        {(['', 'pending', 'sent', 'read', 'failed'] as const).map((key) => (
          <Button key={key || 'all'} size="sm" variant={status === key ? 'secondary' : 'ghost'} onClick={() => choose(key)} data-testid={`email-log-${key || 'all'}`}>
            {key ? `${t(`studio.status.${key}`)} (${data?.counts?.[key] ?? '—'})` : t('studio.all')}
          </Button>
        ))}
      </div>

      {isLoading ? (
        <Skeleton className="h-40" />
      ) : (data?.messages?.length ?? 0) === 0 ? (
        <EmptyState title={t('studio.logEmpty')} body={t('studio.logEmptyHint')} />
      ) : (
        <SmartTable testId="email-log" rows={data?.messages ?? []} columns={columns} rowKey={(m) => m.id} />
      )}

      {(data?.last_page ?? 1) > 1 && (
        <div className="flex justify-center gap-2">
          <Button size="sm" variant="ghost" disabled={page <= 1} onClick={() => setPage(page - 1)}>{t('common.previous')}</Button>
          <span className="t-caption self-center tabular">{page} / {data?.last_page}</span>
          <Button size="sm" variant="ghost" disabled={page >= (data?.last_page ?? 1)} onClick={() => setPage(page + 1)}>{t('common.next')}</Button>
        </div>
      )}
    </div>
  )
}

const whenOf = (m: LoggedEmail) => (m.status === 'pending' && m.scheduled_for ? m.scheduled_for : m.sent_at ?? m.created_at)
