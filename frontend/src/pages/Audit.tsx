import { useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { ArrowLeft, ArrowRight, Bot, CalendarCheck, Coins, FileBarChart, KeyRound, Megaphone, ShieldCheck, ScrollText, UserCheck, Workflow, GitCommitHorizontal } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Badge, BoardCard, BoardGrid, Button, Card, CardBody, EmptyState, ErrorState, MetricPill, PageHeader, Skeleton } from '@/components/ui'
import { AUDIT_CATEGORIES, fetchAudit, type AuditCategory, type AuditEntry } from '@/features/audit'
import { formatLastSeen } from '@/lib/format'
import { cn } from '@/lib/cn'
import { TONE_COLOR } from '@/components/visual/tones'

const ICON: Record<AuditCategory, LucideIcon> = {
  assignment: UserCheck, status: GitCommitHorizontal, reservation: KeyRound, visit: CalendarCheck, deal: Coins,
  automation: Workflow, reports: FileBarChart, permissions: ShieldCheck, campaigns: Megaphone, other: ScrollText,
}

const SOURCE_TONE: Record<AuditEntry['source'], 'neutral' | 'info' | 'warning'> = { user: 'neutral', automation: 'info', system: 'warning' }

const SOURCES = ['user', 'automation', 'system'] as const
type Source = (typeof SOURCES)[number]
const PAGE = 60

/**
 * History: who did what, to what, from what to what, when — and whether a person or the machine did it.
 * One board over what people change in the workspace and what happens to each lead: who (person, rule, sweep),
 * what kind of change, and when. Every figure is a filter of the list under it, and the count on a card is the number
 * of rows it opens. The figures are counted by the server over everything the workspace may read in the window — the
 * list is only a page of it — so a card never counts "what happened to be loaded".
 */
export function AuditPage() {
  const { t, i18n } = useTranslation()
  const [category, setCategory] = useState<AuditCategory | ''>('')
  const [source, setSource] = useState<Source | ''>('')
  const [actor, setActor] = useState<string | null>(null)
  const [bucket, setBucket] = useState<string | null>(null)
  const [days, setDays] = useState(30)
  const [limit, setLimit] = useState(PAGE)
  const Arrow = i18n.dir() === 'rtl' ? ArrowLeft : ArrowRight

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['audit', days, category, source, actor, bucket, limit],
    queryFn: () => fetchAudit({ category, source, actor, bucket, limit }, days),
    placeholderData: keepPreviousData,
  })
  const entries = useMemo(() => data?.entries ?? [], [data])
  const summary = data?.summary ?? null
  const total = summary?.total ?? null

  const filtered = Boolean(category || source || actor || bucket)
  const reset = () => { setCategory(''); setSource(''); setActor(null); setBucket(null); setLimit(PAGE) }
  const narrow = <T,>(set: (v: T) => void) => (v: T) => { set(v); setLimit(PAGE) }
  const categoryCount = (k: AuditCategory) => summary?.categories[k] ?? null
  const maxCategory = Math.max(1, ...Object.values(summary?.categories ?? {}).map((n) => n ?? 0))
  const actors = summary?.actors ?? []
  const maxActor = Math.max(1, ...actors.map((a) => a.count))
  const buckets = summary?.buckets ?? []
  const maxBucket = Math.max(1, ...buckets.map((b) => b.count))
  const everything = (Object.values(summary?.sources ?? {}) as number[]).reduce((sum, n) => sum + n, 0)
  const empty = !isLoading && !isError && summary !== null && everything === 0

  return (
    <>
      <PageHeader
        title={t('audit.title')}
        subtitle={t('audit.subtitle')}
        actions={
          <OptionChips
            label={t('common.date')}
            testId="audit-days"
            value={String(days)}
            onChange={(v) => { setDays(Number(v)); reset() }}
            options={[7, 30, 90, 365].map((d) => ({ key: String(d), label: t('dashboard.lastDays', { count: d }) }))}
          />
        }
      />

      {isError ? (
        <Card><ErrorState onRetry={() => void refetch()} /></Card>
      ) : isLoading || !data ? (
        <Skeleton className="h-64" />
      ) : empty ? (
        <Card><CardBody><EmptyState icon={<ScrollText className="size-6" />} title={t('audit.emptyTitle')} body={t('audit.emptyBody')} /></CardBody></Card>
      ) : (
        <>
          {/* Person, rule or sweep: one bar, each part a filter. */}
          <section className="mb-3 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-3" data-testid="audit-sources">
            <div className="flex h-2.5 gap-0.5 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" dir="ltr" aria-hidden>
              {SOURCES.filter((k) => (summary?.sources[k] ?? 0) > 0).map((k) => (
                <span key={k} data-chart-mark className="h-full" style={{ width: `${((summary?.sources[k] ?? 0) / Math.max(1, everything)) * 100}%`, background: TONE_COLOR[k === 'user' ? 'neutral' : k === 'automation' ? 'brand' : 'warn'] }} />
              ))}
            </div>
            <div className="mt-2 flex flex-wrap gap-1.5">
              {SOURCES.map((k) => (
                <button key={k} type="button" aria-pressed={source === k} data-testid={`audit-source-${k}`} onClick={() => narrow(setSource)(source === k ? '' : k)} className={cn('pressable rounded-full', source === k && 'ring-2 ring-[var(--brand)]')}>
                  <MetricPill label={t(`audit.source.${k}`)} value={summary?.sources[k] ?? null} tone={k === 'user' ? 'neutral' : k === 'automation' ? 'brand' : 'warn'} icon={k === 'automation' ? Bot : k === 'system' ? ShieldCheck : UserCheck} />
                </button>
              ))}
              <MetricPill testId="audit-total" label={t('common.all')} value={everything || null} />
            </div>
          </section>

          {/* What kind of change: a card per kind, its count the rows it opens. */}
          <BoardGrid fill min="9.5rem" className="mb-3" testId="audit-categories">
            {(['', ...AUDIT_CATEGORIES.filter((k) => (categoryCount(k) ?? 0) > 0 || k === category)] as const).map((key) => {
              const Icon = key ? (ICON[key] ?? ScrollText) : ScrollText
              const count = key ? categoryCount(key) : (everything || null)

              return (
                <BoardCard
                  key={key || 'all'}
                  testId={`audit-card-${key || 'all'}`}
                  openTestId={`audit-cat-${key || 'all'}`}
                  icon={Icon}
                  tone={key === 'automation' ? 'brand' : key === 'permissions' ? 'warn' : 'neutral'}
                  title={t(key ? `audit.category.${key}` : 'audit.category.all')}
                  figure={count ?? '—'}
                  share={key && count !== null ? (count / maxCategory) * 100 : null}
                  active={category === key}
                  wholeCard
                  onOpen={() => narrow(setCategory)(category === key ? '' : key)}
                />
              )
            })}
          </BoardGrid>

          <BoardGrid fill min="18rem" className="mb-3">
            {/* Who: the most active people, each a filter. */}
            <BoardCard icon={UserCheck} title={t('audit.source.user')} testId="audit-actors">
              {actors.length === 0 ? <p className="t-caption">—</p> : (
                <ul className="space-y-1">
                  {actors.map((a, i) => (
                    <li key={a.id}>
                      <button type="button" aria-pressed={actor === a.id} data-testid={`audit-actor-${i}`} onClick={() => narrow(setActor)(actor === a.id ? null : a.id)} title={a.name} className={cn('pressable flex w-full min-w-0 items-center gap-2 rounded-lg px-1.5 py-1 text-start', actor === a.id && 'bg-[color-mix(in_srgb,var(--brand)_10%,transparent)]')}>
                        <span className="min-w-0 flex-1 truncate text-[0.9375rem]">{a.name}</span>
                        <span className="h-1.5 w-20 shrink-0 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" dir="ltr"><span data-chart-mark className="block h-full rounded-full bg-[var(--brand)]" style={{ width: `${(a.count / maxActor) * 100}%` }} /></span>
                        <b className="w-10 shrink-0 text-end text-[0.875rem] tabular-nums">{a.count}</b>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </BoardCard>

            {/* When: activity over the window, each bar a filter. */}
            <BoardCard icon={CalendarCheck} title={t('common.date')} testId="audit-timeline" tone="brand">
              <div className="flex h-20 items-end gap-0.5" dir="ltr" role="group" aria-label={t('common.date')}>
                {buckets.map((b) => (
                  <button key={b.key} type="button" aria-pressed={bucket === b.key} data-testid={`audit-day-${b.key}`} title={`${b.key} · ${b.count}`} onClick={() => narrow(setBucket)(bucket === b.key ? null : b.key)} className="group flex h-full min-w-1 flex-1 items-end">
                    <span data-chart-mark className="block w-full rounded-t-sm" style={{ height: `${Math.max(6, (b.count / maxBucket) * 100)}%`, background: bucket === b.key || !bucket ? 'var(--brand)' : 'color-mix(in srgb, var(--brand) 30%, transparent)' }} />
                  </button>
                ))}
              </div>
            </BoardCard>
          </BoardGrid>

          <div className="mb-2 flex min-h-8 flex-wrap items-center gap-2" data-testid="audit-result-bar">
            <MetricPill testId="audit-visible" label={t('audit.title')} value={total === null ? null : filtered ? `${total} / ${everything}` : total} tone="brand" />
            {filtered && <Button size="sm" variant="ghost" onClick={reset} data-testid="audit-reset">{t('boards.clear')}</Button>}
          </div>

          {entries.length === 0 ? (
            <Card><CardBody><EmptyState icon={<ScrollText className="size-6" />} title={t('audit.emptyTitle')} body={t('audit.emptyBody')} /></CardBody></Card>
          ) : (
            <ul className="space-y-1.5" data-testid="audit-list">
              {entries.map((entry) => {
                const Icon = entry.source === 'automation' ? Bot : (ICON[entry.category] ?? ScrollText)

                return (
                  <li key={entry.id} data-testid={`audit-${entry.action}`} data-category={entry.category} data-source={entry.source} className="flex flex-wrap items-center gap-x-3 gap-y-1.5 rounded-xl bg-[var(--color-surface)] px-3 py-2 shadow-[var(--shadow-card)]">
                    <span className="grid size-9 shrink-0 place-items-center rounded-full bg-[var(--color-surface-muted)] text-[var(--color-ink-muted)]" aria-hidden><Icon className="size-[1.125rem]" /></span>
                    <div className="min-w-0 flex-1 basis-40">
                      <p className="truncate text-[0.9375rem] font-semibold" title={[t(`audit.action.${entry.action}`, { defaultValue: entry.action }), entry.subject].filter(Boolean).join(" · ")}>
                        {t(`audit.action.${entry.action}`, { defaultValue: entry.action })}
                        {entry.subject && (entry.lead_id ? <Link to={`/leads/${entry.lead_id}`} className="ms-2 font-normal hover:underline" title={entry.subject}>{entry.subject}</Link> : <span className="ms-2 font-normal text-[var(--color-ink-muted)]" title={entry.subject}>{entry.subject}</span>)}
                      </p>
                      <p className="t-caption flex flex-wrap items-center gap-x-2">
                        <span className="truncate" title={entry.actor ?? undefined}>{entry.actor ?? t(`audit.source.${entry.source}`)}</span>
                        <span>{entry.at ? formatLastSeen(entry.at, i18n.language) : '—'}</span>
                      </p>
                    </div>
                    {(entry.before || entry.after) && (
                      <span className="order-last flex w-full min-w-0 items-center gap-1.5 text-[0.875rem] sm:order-none sm:w-auto sm:max-w-[40%] sm:shrink" data-testid="audit-change">
                        {entry.before && <span className="truncate rounded-md bg-[var(--color-surface-muted)] px-1.5 py-0.5 text-[var(--color-ink-muted)] line-through" dir="auto" title={entry.before}>{entry.before}</span>}
                        {entry.before && entry.after && <Arrow className="size-3.5 shrink-0 text-[var(--color-ink-subtle)]" aria-hidden />}
                        {entry.after && <span className="truncate rounded-md bg-[color-mix(in_srgb,var(--brand)_12%,transparent)] px-1.5 py-0.5 font-semibold" dir="auto" title={entry.after}>{entry.after}</span>}
                      </span>
                    )}
                    <Badge tone={SOURCE_TONE[entry.source] ?? 'neutral'} className="shrink-0">{t(`audit.source.${entry.source}`, { defaultValue: '—' })}</Badge>
                  </li>
                )
              })}
              {total !== null && total > entries.length && limit < 300 && (
                <li className="flex justify-center pt-1"><Button variant="outline" size="sm" onClick={() => setLimit((n) => Math.min(300, n + PAGE * 2))} data-testid="audit-more">{t('boards.more', { count: total - entries.length })}</Button></li>
              )}
            </ul>
          )}
        </>
      )}
    </>
  )
}
