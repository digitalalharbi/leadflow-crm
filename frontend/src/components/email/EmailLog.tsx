import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Badge, Button, Card, CardBody, EmptyState, Skeleton } from '@/components/ui'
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

  return (
    <Card>
      <CardBody className="space-y-3">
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
          <ul className="divide-y divide-[var(--color-line)]" data-testid="email-log">
            {data?.messages.map((message) => <Row key={message.id} message={message} />)}
          </ul>
        )}

        {(data?.last_page ?? 1) > 1 && (
          <div className="flex justify-center gap-2">
            <Button size="sm" variant="ghost" disabled={page <= 1} onClick={() => setPage(page - 1)}>{t('common.previous')}</Button>
            <span className="t-caption self-center tabular">{page} / {data?.last_page}</span>
            <Button size="sm" variant="ghost" disabled={page >= (data?.last_page ?? 1)} onClick={() => setPage(page + 1)}>{t('common.next')}</Button>
          </div>
        )}
      </CardBody>
    </Card>
  )
}

function Row({ message }: { message: LoggedEmail }) {
  const { t } = useTranslation()
  const when = message.status === 'pending' && message.scheduled_for ? message.scheduled_for : message.sent_at ?? message.created_at

  return (
    <li className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
      <span className="min-w-0">
        <span className="block truncate font-medium" title={message.subject ?? undefined}>{message.subject ?? '—'}</span>
        <span className="t-caption block">
          {message.lead_id ? <Link className="underline" to={`/leads/${message.lead_id}`}>{message.lead_name ?? '—'}</Link> : (message.lead_name ?? '—')}
          {' · '}<span dir="ltr">{message.to ?? '—'}</span>
        </span>
        {message.failure_reason && <span className="block truncate text-[0.8125rem] text-[var(--color-status-lost)]" title={message.failure_reason}>{message.failure_reason}</span>}
      </span>
      <span className="flex items-center gap-2">
        <span className="t-caption tabular">{formatDateTime(when)}</span>
        <Badge tone={TONE[message.status]}>{t(`studio.status.${message.status}`)}</Badge>
      </span>
    </li>
  )
}
