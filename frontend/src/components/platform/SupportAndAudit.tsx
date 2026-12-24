import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Search } from 'lucide-react'
import { Badge, Button, Card, CardBody, CardHeader, ErrorState, Pagination, SkeletonTable } from '@/components/ui'
import { FilterChips } from '@/components/boards/FilterChips'
import { useDebounced } from '@/hooks/useDebounced'
import { apiGet, apiGetPaginated, apiPost } from '@/lib/api'
import { formatDateTime, initials } from '@/lib/format'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import type { PaginationMeta } from '@/types/api'

interface SupportSession {
  id: string
  tenant: { id: string; name: string } | null
  as: { name: string; email: string } | null
  by: { name: string } | null
  reason: string
  started_at: string
  expires_at: string
  ended_at: string | null
  ended_by: string | null
  live: boolean
}

interface AuditRow {
  id: number
  action: string
  actor: { name: string; email: string } | null
  tenant: { id: string; name: string } | null
  changes: Record<string, unknown> | null
  ip: string | null
  created_at: string
}

/** Every support session: who entered which company, as whom, why, and whether it is still open. */
export function SupportSessions() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform-impersonations'],
    queryFn: () => apiGet<{ sessions: SupportSession[] }>('/super-admin/impersonations'),
  })
  const revoke = useMutation({
    mutationFn: (id: string) => apiPost(`/super-admin/impersonations/${id}/revoke`),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['platform-impersonations'] }),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (isLoading) return <SkeletonTable rows={4} cols={4} />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  return (
    <Card data-testid="support-sessions">
      <CardHeader title={t('platformAdmin.supportSessions')} description={t('platformAdmin.supportHint')} />
      <CardBody>
        {data.sessions.length === 0 ? <p className="t-caption">{t('platformAdmin.noSessions')}</p> : (
          <ul className="divide-y divide-[var(--color-line)]">
            {data.sessions.map((s) => (
              <li key={s.id} className="flex flex-wrap items-center gap-2 py-2 text-[0.9375rem]">
                <span className="font-medium">{s.tenant?.name}</span>
                <span className="t-caption"><bdi dir="ltr">{s.as?.email}</bdi></span>
                <span className="t-caption">· {s.reason}</span>
                <span className="t-caption">· {formatDateTime(s.started_at, i18n.language)}</span>
                {s.live ? <Badge tone="warning">{t('platformAdmin.live')}</Badge> : <Badge tone="neutral">{t('platformAdmin.ended')}</Badge>}
                {s.live && <Button size="sm" variant="ghost" className="ms-auto" onClick={() => revoke.mutate(s.id)}>{t('platformAdmin.revoke')}</Button>}
              </li>
            ))}
          </ul>
        )}
      </CardBody>
    </Card>
  )
}

const SECRET_KEY = /password|secret|token|key|credential/i

/** Flattens a change record into short "name: value" pairs; anything key-like shows as dots, long values are clipped. */
export function flattenChanges(changes: Record<string, unknown> | null, prefix = ''): Array<[string, string]> {
  if (!changes) return []

  return Object.entries(changes).flatMap(([key, value]): Array<[string, string]> => {
    const name = prefix ? `${prefix}.${key}` : key

    if (value !== null && typeof value === 'object' && !Array.isArray(value)) return flattenChanges(value as Record<string, unknown>, name)
    if (SECRET_KEY.test(key)) return [[name, '••••']]

    const text = Array.isArray(value) ? value.join(', ') : String(value ?? '—')

    return [[name, text.length > 80 ? `${text.slice(0, 80)}…` : text]]
  })
}

const PERIODS = ['1', '7', '30', '90'] as const

/**
 * The platform's own trail, as a board: kind chips that count what pressing them keeps, a period, a search over the
 * action or the company, and a card per entry (who, what kind, which company, when). A card opens its changes as
 * name/value pairs, never raw JSON, and anything key-like is masked on the screen as well as on the server.
 */
export function PlatformAuditList() {
  const { t, i18n } = useTranslation()
  const [page, setPage] = useState(1)
  const [group, setGroup] = useState('')
  const [days, setDays] = useState('')
  const [query, setQuery] = useState('')
  const [open, setOpen] = useState<number | null>(null)
  const search = useDebounced(query, 300)
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform-audit', page, group, days, search],
    queryFn: () => apiGetPaginated<AuditRow[]>('/super-admin/audit', { page, group: group || undefined, days: days || undefined, q: search || undefined }) as Promise<{ data: AuditRow[]; meta: (PaginationMeta & { facets?: Record<string, number> }) | undefined }>,
    placeholderData: (previous) => previous,
  })
  const facets = data?.meta?.facets ?? {}
  const kinds = Object.keys(facets)
  const reset = <T,>(set: (v: T) => void) => (v: T) => { set(v); setPage(1); setOpen(null) }

  return (
    <div className="space-y-3" data-testid="platform-audit">
      <div className="space-y-2 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]">
        <div className="flex min-w-0 flex-wrap items-center gap-2">
          <label className="relative min-w-40 max-w-72 flex-1">
            <Search className="pointer-events-none absolute start-2.5 top-1/2 size-4 -translate-y-1/2 text-[var(--color-ink-subtle)]" aria-hidden />
            <input type="search" dir="ltr" value={query} onChange={(e) => reset(setQuery)(e.target.value)} placeholder={t('platformAdmin.audit2.search')} aria-label={t('platformAdmin.audit2.search')} data-testid="audit-search"
              className="h-9 w-full min-w-0 rounded-full border border-[var(--color-line)] bg-[var(--color-surface)] ps-8 pe-3 text-[0.875rem]" />
          </label>
          <FilterChips label={t('platformAdmin.audit2.period')} allLabel={t('platformAdmin.audit2.all')} testId="audit-period" value={days} onChange={reset(setDays)} options={PERIODS.map((d) => ({ key: d, label: t(`platformAdmin.audit2.d${d}`) }))} />
        </div>
        <FilterChips
          label={t('platformAdmin.audit2.kind')}
          allLabel={t('platformAdmin.audit2.all')}
          testId="audit-kind"
          value={group}
          onChange={reset(setGroup)}
          options={kinds.map((k) => ({ key: k, label: `${t(`platformAdmin.audit2.kinds.${k}`, { defaultValue: k })} ${facets[k]}` }))}
        />
      </div>

      {isLoading ? <SkeletonTable rows={6} cols={3} /> : isError || !data ? <ErrorState onRetry={() => void refetch()} /> : data.data.length === 0 ? (
        <p className="py-6 text-center text-[var(--color-ink-muted)]" data-testid="audit-empty">{t('platformAdmin.audit2.none')}</p>
      ) : (
        <>
          <ul className="grid min-w-0 gap-1.5" data-testid="platform-audit-list">
            {data.data.map((row) => {
              const [kind, ...rest] = row.action.split('.')
              const pairs = open === row.id ? flattenChanges(row.changes) : []

              return (
                <li key={row.id} className="min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-2.5 shadow-[var(--shadow-card)]" data-testid="platform-audit-row">
                  <button type="button" onClick={() => setOpen(open === row.id ? null : row.id)} aria-expanded={open === row.id} className="pressable flex w-full min-w-0 items-center gap-2.5 text-start">
                    <span className="grid size-8 shrink-0 place-items-center rounded-full bg-[var(--brand-soft)] text-[0.8125rem] font-bold text-[var(--brand)]" aria-hidden>{initials(row.actor?.name ?? t('platformAdmin.system'))}</span>
                    <span className="min-w-0 flex-1">
                      <span className="flex min-w-0 items-center gap-1.5">
                        <span className="shrink-0 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem] font-semibold">{t(`platformAdmin.audit2.kinds.${kind}`, { defaultValue: kind })}</span>
                        <code dir="ltr" className="truncate text-[0.8125rem]" title={row.action}>{rest.join('.')}</code>
                      </span>
                      <span className="block truncate text-[0.8125rem] text-[var(--color-ink-muted)]" title={row.tenant?.name}>{row.actor?.name ?? t('platformAdmin.system')}{row.tenant ? ` · ${row.tenant.name}` : ''}</span>
                    </span>
                    <time className="shrink-0 text-[0.8125rem] text-[var(--color-ink-muted)]" dateTime={row.created_at}>{formatDateTime(row.created_at, i18n.language)}</time>
                  </button>
                  {pairs.length > 0 && (
                    <dl className="mt-2 grid gap-1 rounded-xl bg-[var(--color-surface-muted)] p-2 sm:grid-cols-2" data-testid="audit-diff">
                      {pairs.map(([name, value]) => (
                        <div key={name} className="flex min-w-0 gap-1.5 text-[0.8125rem]">
                          <dt className="shrink-0 font-semibold" dir="ltr">{name}</dt>
                          <dd className="min-w-0 truncate text-[var(--color-ink-muted)]" dir="ltr" title={value}>{value}</dd>
                        </div>
                      ))}
                    </dl>
                  )}
                </li>
              )
            })}
          </ul>
          {data.meta && data.meta.last_page > 1 && <Pagination meta={data.meta} onPageChange={setPage} />}
        </>
      )}
    </div>
  )
}
