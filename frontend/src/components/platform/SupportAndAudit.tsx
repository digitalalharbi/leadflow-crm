import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { LifeBuoy, Search } from 'lucide-react'
import { ActionPill } from './ActionPill'
import { Button, CompactList, CompactRow, DetailSheet, EmptyState, ErrorState, Pagination, Sheet, SkeletonTable } from '@/components/ui'
import { FilterChips } from '@/components/boards/FilterChips'
import { Hint } from '@/components/boards/Hint'
import { useDebounced } from '@/hooks/useDebounced'
import { apiGet, apiGetPaginated, apiPost } from '@/lib/api'
import { formatDateTime } from '@/lib/format'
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

/**
 * Every support session as a card: which company was entered, as whom and why, and whether it is still open. A live
 * session is a decision (end it), and ending one takes a confirming step because it cuts a person off mid-work.
 */
export function SupportSessions() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [filter, setFilter] = useState<'' | 'live' | 'ended'>('')
  const [ending, setEnding] = useState<SupportSession | null>(null)
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform-impersonations'],
    queryFn: () => apiGet<{ sessions: SupportSession[] }>('/super-admin/impersonations'),
  })
  const revoke = useMutation({
    mutationFn: (id: string) => apiPost(`/super-admin/impersonations/${id}/revoke`),
    onSuccess: () => { setEnding(null); void queryClient.invalidateQueries({ queryKey: ['platform-impersonations'] }) },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (isLoading) return <SkeletonTable rows={4} cols={4} />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  const live = data.sessions.filter((s) => s.live).length
  const shown = data.sessions.filter((s) => !filter || (filter === 'live') === s.live)

  return (
    <div className="space-y-3" data-testid="support-sessions">
      <div className="flex min-w-0 flex-wrap items-center gap-1.5">
        <ActionPill label={t('platformAdmin.live')} value={live} tone={live > 0 ? 'warn' : 'good'} testId="support-live-count" pressed={filter === 'live'} onPress={() => setFilter(filter === 'live' ? '' : 'live')} />
        <ActionPill label={t('platformAdmin.ended')} value={data.sessions.length - live} pressed={filter === 'ended'} testId="support-ended-count" onPress={() => setFilter(filter === 'ended' ? '' : 'ended')} />
        <Hint text={t('platformAdmin.supportHint')} />
      </div>
      <FilterChips
        label={t('platformAdmin.supportSessions')} allLabel={t('platformAdmin.audit2.all')} testId="support-filter" value={filter} onChange={(k) => setFilter(k as '' | 'live' | 'ended')}
        options={[{ key: 'live', label: t('platformAdmin.live') }, { key: 'ended', label: t('platformAdmin.ended') }]}
      />
      {shown.length === 0 ? <EmptyState icon={<LifeBuoy className="size-6" aria-hidden />} title={t('platformAdmin.noSessions')} next={{ label: t('platformAdmin.sections.companies'), to: '/platform/companies' }} /> : (
        <CompactList label={t('platformAdmin.supportSessions')} testId="support-grid">
          {shown.map((s) => (
            <CompactRow
              key={s.id}
              testId={`support-${s.id}`}
              title={s.tenant?.name ?? '—'}
              subtitle={`${s.as?.email ?? '—'} · ${s.reason}`}
              tone={s.live ? 'warn' : 'neutral'}
              mark={s.live ? t('platformAdmin.live') : t('platformAdmin.ended')}
              icon={LifeBuoy}
              figure={formatDateTime(s.started_at, i18n.language)}
              action={s.live ? <Button size="sm" variant="ghost" onClick={() => setEnding(s)} data-testid={`support-revoke-${s.id}`}>{t('platformAdmin.revoke')}</Button> : undefined}
            />
          ))}
        </CompactList>
      )}
      <Sheet
        open={ending !== null}
        onClose={() => setEnding(null)}
        title={t('platformAdmin.revoke')}
        busy={revoke.isPending}
        doneLabel={t('platformAdmin.revoke')}
        onDone={() => ending && revoke.mutate(ending.id)}
        testId="support-confirm"
        steps={[{ key: 'confirm', title: t('platformAdmin.revoke'), body: (
          <div className="space-y-1" data-testid="support-confirm-body">
            <p className="text-[0.9375rem] font-semibold">{ending?.tenant?.name}</p>
            <p className="t-caption"><bdi dir="ltr">{ending?.as?.email}</bdi></p>
            <p className="t-caption">{t('platformAdmin.supportRevokeBody')}</p>
          </div>
        ) }]}
      />
    </div>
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
          <CompactList label={t('platformAdmin.sections.audit')} testId="platform-audit-list">
            {data.data.map((row) => {
              const [kind, ...rest] = row.action.split('.')

              return (
                <CompactRow
                  key={row.id}
                  testId="platform-audit-row"
                  title={`${t(`platformAdmin.audit2.kinds.${kind}`, { defaultValue: kind })} · ${rest.join('.')}`}
                  subtitle={`${row.actor?.name ?? t('platformAdmin.system')}${row.tenant ? ` · ${row.tenant.name}` : ''}`}
                  figure={formatDateTime(row.created_at, i18n.language)}
                  onOpen={() => setOpen(row.id)}
                  selected={open === row.id}
                />
              )
            })}
          </CompactList>
          {(() => {
            const row = data.data.find((r) => r.id === open)
            const pairs = row ? flattenChanges(row.changes) : []

            return (
              <DetailSheet open={row !== undefined} onClose={() => setOpen(null)} title={row ? row.action : ''} subtitle={row ? `${row.actor?.name ?? t('platformAdmin.system')} · ${formatDateTime(row.created_at, i18n.language)}${row.ip ? ` · ${row.ip}` : ''}` : ''} testId="audit-detail">
                {row?.tenant && (
                  <Link to={`/platform/companies/${row.tenant.id}`} className="pressable mb-2 inline-flex items-center rounded-full bg-[var(--brand-soft)] px-2.5 py-0.5 text-[0.8125rem] font-semibold text-[var(--brand)]" data-testid="audit-open-company">
                    {t('platformAdmin.audit2.openCompany')} · {row.tenant.name}
                  </Link>
                )}
                {pairs.length > 0 ? (
                  <dl className="grid gap-1 sm:grid-cols-2" data-testid="audit-diff">
                    {pairs.map(([name, value]) => (
                      <div key={name} className="flex min-w-0 gap-1.5 text-[0.8125rem]">
                        <dt className="shrink-0 font-semibold" dir="ltr">{name}</dt>
                        <dd className="min-w-0 truncate text-[var(--color-ink-muted)]" dir="ltr" title={value}>{value}</dd>
                      </div>
                    ))}
                  </dl>
                ) : <p className="t-caption">—</p>}
              </DetailSheet>
            )
          })()}
          {data.meta && data.meta.last_page > 1 && <Pagination meta={data.meta} onPageChange={setPage} />}
        </>
      )}
    </div>
  )
}
