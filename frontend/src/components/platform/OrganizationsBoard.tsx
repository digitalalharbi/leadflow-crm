import { useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Check, ChevronDown, Clock, Flame, Pause, Play, RotateCcw, Search, X } from 'lucide-react'
import { apiGet, apiPatch, apiPost } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { useDebounced } from '@/hooks/useDebounced'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'
import { formatCurrency, formatLastSeen, formatNumber, initials } from '@/lib/format'
import { Button, Card, EmptyState, ErrorState, Input, SkeletonCards } from '@/components/ui'
import { FilterChips } from '@/components/boards/FilterChips'
import type { TenantSummary } from '@/types/api'

export type OrgHealth = 'healthy' | 'quiet' | 'attention' | 'suspended'
export type OrgRenewal = 'lapsed' | 'soon' | 'later' | 'open'
type UsageKey = 'projects' | 'leads_per_month' | 'storage_mb'

export interface OrgCard {
  id: string
  name: string
  slug: string
  system_name: string | null
  color: string | null
  plan: { key: string; name: string | null }
  is_active: boolean
  health: OrgHealth
  /** Why the owner should look, worst first, ranked on the server over every company. Empty when nothing needs them. */
  reasons?: string[]
  /** Failed jobs of this company in the last seven days; null when none is attributed to it (never a zero). */
  failed_jobs?: number | null
  priority?: number
  seats: { used: number; limit: number | null }
  usage: Record<UsageKey, { used: number; limit: number | null }>
  pulse: number[]
  leads_14d: number
  last_lead_at: string | null
  renewal: { kind: 'trial' | 'paid'; state: OrgRenewal; ends_at: string | null; days_left: number | null }
  created_at: string
}

interface BoardPlan { key: string; name: string | null; price_monthly: string | null; currency: string | null; included_seats: number | null; is_active: boolean }

interface BoardData {
  cards: OrgCard[]
  meta: { total: number; page: number; per_page: number; last_page: number }
  counts: { all: number; health: Record<OrgHealth, number>; renewal: Record<OrgRenewal, number>; plans: Record<string, number>; reasons?: Record<string, number> }
  plans: BoardPlan[]
}

const HEALTH_COLOR: Record<OrgHealth, string> = {
  healthy: 'var(--color-success)',
  quiet: 'var(--color-info)',
  attention: 'var(--color-warning)',
  suspended: 'var(--color-danger)',
}

const RENEWAL_COLOR: Record<OrgRenewal, string> = {
  lapsed: 'var(--color-danger)',
  soon: 'var(--color-warning)',
  later: 'var(--color-success)',
  open: 'var(--color-ink-subtle)',
}

const USAGE_KEYS: UsageKey[] = ['projects', 'leads_per_month', 'storage_mb']
const PLAN_PALETTE = ['#1D5E52', '#B8860B', '#5B6CC4', '#B5483A', '#2E8AA0', '#7A5C99']

/**
 * The platform owner's board: one card per organization — plan, seats as a ring, usage against each limit, a
 * fourteen-day pulse, health, renewal, and suspend/resume in one press. Every chip's number is the length of the list it
 * opens (the server counts them over the same cards), and a value that cannot be known is a dash, never a zero.
 */
export function OrganizationsBoard({ onOpen }: { onOpen: (tenant: TenantSummary) => void }) {
  const { t, i18n } = useTranslation()
  const lang = i18n.language
  const [search, setSearch] = useState('')
  // The business board's numbers open this list: ?plan=, ?status= and ?new=1 arrive here as the same filters the chips set.
  const [params, setParams] = useSearchParams()
  const [plan, setPlan] = useState(params.get('plan') ?? '')
  const [health, setHealth] = useState(params.get('health') ?? '')
  const [renewal, setRenewal] = useState(params.get('renewal') ?? '')
  const status = params.get('status') ?? ''
  const fresh = params.get('new') === '1'
  const dropParam = (key: string) => { const next = new URLSearchParams(params); next.delete(key); setParams(next, { replace: true }); setPages(1) }
  const [pages, setPages] = useState(1)
  const [sort, setSort] = useState<'name' | 'priority'>('name')
  const [reason, setReason] = useState(params.get('reason') ?? '')
  const debounced = useDebounced(search)

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform-org-board', debounced, plan, health, renewal, status, fresh, sort, reason, pages],
    queryFn: () =>
      apiGet<BoardData>('/super-admin/organizations/board', {
        search: debounced || undefined,
        plan: plan || undefined,
        health: health || undefined,
        renewal: renewal || undefined,
        status: status || undefined,
        new: fresh ? 1 : undefined,
        sort: sort === 'priority' ? 'priority' : undefined,
        reason: reason || undefined,
        per_page: 24 * pages,
      }),
    placeholderData: (previous) => previous,
  })

  const narrow = <T,>(set: (v: T) => void) => (v: T) => { set(v); setPages(1) }
  const filtered = Boolean(debounced || plan || health || renewal || status || fresh || reason)

  if (isError && !data) return <ErrorState onRetry={() => void refetch()} />

  const planColor = (key: string) => PLAN_PALETTE[Math.max(0, (data?.plans ?? []).findIndex((p) => p.key === key)) % PLAN_PALETTE.length]

  return (
    <div className="space-y-3" data-testid="org-board">
      <Card className="space-y-2.5 p-3">
        <div className="flex flex-wrap items-center gap-2">
          <div className="relative min-w-0 flex-1 sm:max-w-xs">
            <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-[var(--color-ink-subtle)]" aria-hidden />
            <Input
              className="ps-9"
              placeholder={t('superAdmin.searchPlaceholder')}
              aria-label={t('superAdmin.searchPlaceholder')}
              data-testid="tenant-search"
              value={search}
              onChange={(e) => { setSearch(e.target.value); setPages(1) }}
            />
          </div>
          {status && (
            <button type="button" onClick={() => dropParam('status')} className="pressable inline-flex items-center gap-1 rounded-full bg-[var(--brand)] px-2.5 py-1 text-[0.875rem] font-medium text-[var(--brand-ink)]" data-testid="org-status-chip">
              {t(`billing.state.${status}`)}<X className="size-3.5" aria-hidden />
            </button>
          )}
          {fresh && (
            <button type="button" onClick={() => dropParam('new')} className="pressable inline-flex items-center gap-1 rounded-full bg-[var(--brand)] px-2.5 py-1 text-[0.875rem] font-medium text-[var(--brand-ink)]" data-testid="org-new-chip">
              {t('platformAdmin.kpi.new30')}<X className="size-3.5" aria-hidden />
            </button>
          )}
          <button type="button" aria-pressed={sort === 'priority'} onClick={() => { setSort(sort === 'priority' ? 'name' : 'priority'); setPages(1) }} data-testid="org-sort-priority"
            className={cn('pressable inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-[0.875rem] font-medium', sort === 'priority' ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
            <Flame className="size-3.5" aria-hidden />{t('orgBoard.priority')}
          </button>
          <span className="t-caption ms-auto tabular" data-testid="org-count">
            {data ? t('orgBoard.shown', { count: data.meta.total }) : '—'}
          </span>
        </div>

        <FilterChips
          label={t('orgBoard.health')}
          testId="org-health"
          allLabel={`${t('orgBoard.all')} ${data ? formatNumber(sum(data.counts.health), lang) : '—'}`}
          value={health}
          onChange={narrow(setHealth)}
          options={(['healthy', 'quiet', 'attention', 'suspended'] as const).map((key) => ({
            key,
            color: HEALTH_COLOR[key],
            label: `${t(`orgBoard.healthState.${key}`)} ${data ? formatNumber(data.counts.health[key], lang) : '—'}`,
          }))}
        />

        {/* Plans side by side: price and seats on hover, the number of companies on each. */}
        <div role="group" aria-label={t('orgBoard.plan')} data-testid="org-plans" className="flex min-w-0 flex-wrap items-center gap-1">
          <span className="t-caption me-1 shrink-0">{t('orgBoard.plan')}</span>
          {(data?.plans ?? []).filter((p) => p.is_active || (data?.counts.plans[p.key] ?? 0) > 0).map((p) => {
            const on = plan === p.key
            const price = p.price_monthly !== null && p.currency
              ? t('orgBoard.perMonth', { price: formatCurrency(Number(p.price_monthly), p.currency, lang) })
              : t('orgBoard.notPriced')
            const tip = `${p.name ?? p.key} — ${price} · ${p.included_seats ?? '—'} ${t('orgBoard.seats')}`
            return (
              <button
                key={p.key}
                type="button"
                title={tip}
                aria-pressed={on}
                data-testid={`org-plan-${p.key}`}
                onClick={() => narrow(setPlan)(on ? '' : p.key)}
                className={cn(
                  'pressable inline-flex min-w-0 max-w-40 items-center gap-1.5 rounded-full px-2.5 py-1 text-[0.875rem] font-medium transition-colors',
                  on ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]',
                )}
              >
                <span aria-hidden className="size-2 shrink-0 rounded-full" style={{ background: planColor(p.key) }} />
                <span className="truncate">{p.name ?? p.key}</span>
                <span className="tabular opacity-80">{formatNumber(data?.counts.plans[p.key] ?? 0, lang)}</span>
              </button>
            )
          })}
        </div>

        <FilterChips
          label={t('orgBoard.priority')}
          testId="org-reason"
          allLabel={t('orgBoard.all')}
          value={reason}
          onChange={narrow(setReason)}
          options={Object.keys(data?.counts.reasons ?? {}).filter((key) => (data?.counts.reasons?.[key] ?? 0) > 0 || key === reason).map((key) => ({
            key,
            color: key === 'quiet' || key === 'ending_soon' ? 'var(--color-warning)' : 'var(--color-danger)',
            label: `${t(`orgBoard.reason.${key}`)} ${formatNumber(data?.counts.reasons?.[key] ?? 0, lang)}`,
          }))}
        />

        <FilterChips
          label={t('orgBoard.renewal')}
          testId="org-renewal"
          allLabel={t('orgBoard.all')}
          value={renewal}
          onChange={narrow(setRenewal)}
          options={(['lapsed', 'soon', 'later', 'open'] as const).map((key) => ({
            key,
            color: RENEWAL_COLOR[key],
            label: `${t(`orgBoard.renewalState.${key}`)} ${data ? formatNumber(data.counts.renewal[key], lang) : '—'}`,
          }))}
        />
      </Card>

      {isLoading && !data ? (
        <SkeletonCards count={6} />
      ) : (data?.cards.length ?? 0) === 0 ? (
        <EmptyState
          title={filtered ? t('superAdmin.noMatches') : t('superAdmin.tenants')}
          actions={filtered ? <Button variant="ghost" onClick={() => { setSearch(''); setPlan(''); setHealth(''); setRenewal(''); setReason('') }}>{t('common.clearFilters')}</Button> : undefined}
        />
      ) : (
        <>
          <div className="grid grid-cols-1 gap-2 lg:grid-cols-2 2xl:grid-cols-3">
            {data!.cards.map((card) => (
              <OrgCardView key={card.id} card={card} planColor={planColor(card.plan.key)} onOpen={onOpen} />
            ))}
          </div>
          {data!.meta.total > data!.cards.length && (
            <div className="flex justify-center">
              <Button variant="ghost" onClick={() => setPages((n) => n + 1)} data-testid="org-more">{t('orgBoard.more')}</Button>
            </div>
          )}
        </>
      )}
    </div>
  )
}

const sum = (rec: Record<string, number>) => Object.values(rec).reduce((a, b) => a + b, 0)

function OrgCardView({ card, planColor, onOpen }: { card: OrgCard; planColor: string; onOpen: (tenant: TenantSummary) => void }) {
  const { t, i18n } = useTranslation()
  const lang = i18n.language
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [confirming, setConfirming] = useState(false)
  const [retryAsk, setRetryAsk] = useState(false)
  const [more, setMore] = useState(false)

  // Only this company's failed jobs go back on the queue; the server audits it and never reads a payload.
  const retryJobs = useMutation({
    mutationFn: () => apiPost<{ retried: number }>(`/super-admin/organizations/${card.id}/retry-failed`, { confirm: true }),
    onSuccess: (res) => {
      setRetryAsk(false)
      for (const key of ['platform-org-board', 'platform-queue-health']) void queryClient.invalidateQueries({ queryKey: [key] })
      toast(t('orgBoard.retried', { count: res.retried }), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  // The same call the detail panel makes: it ends the company's sessions and writes the platform audit row, and deletes nothing.
  const toggle = useMutation({
    mutationFn: (active: boolean) => apiPatch(`/super-admin/tenants/${card.id}`, { is_active: active }),
    onSuccess: () => {
      setConfirming(false)
      for (const key of ['platform-org-board', 'platform-tenants', 'platform-stats']) void queryClient.invalidateQueries({ queryKey: [key] })
      toast(t('settings.saved'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const open = () =>
    onOpen({
      id: card.id, name: card.name, slug: card.slug, system_name: card.system_name, logo_url: null, primary_color: card.color,
      plan: card.plan.key, subscription_status: '', trial_ends_at: null, subscription_ends_at: null, is_active: card.is_active,
      users_count: null, leads_count: null, leads_last_30_days: null, last_lead_at: card.last_lead_at, created_at: card.created_at,
    })

  const r = card.renewal
  const renewalLabel =
    r.state === 'lapsed' ? t('orgBoard.renewalState.lapsed')
    : r.days_left !== null ? t('orgBoard.daysLeft', { count: r.days_left })
    : '—'

  return (
    <Card
      role="button"
      tabIndex={0}
      onClick={open}
      onKeyDown={(e) => { if (e.target === e.currentTarget && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); open() } }}
      data-testid={`tenant-row-${card.slug}`}
      data-health={card.health}
      className={cn('pressable flex min-w-0 cursor-pointer flex-col gap-1.5 px-3 py-2', !card.is_active && 'opacity-90')}
    >
      <div className="flex min-w-0 items-center gap-2">
        <span
          className="grid size-7 shrink-0 place-items-center rounded-[var(--radius-control)] text-[0.75rem] font-semibold text-white"
          style={{ background: card.color ?? 'var(--brand)' }}
          aria-hidden
        >
          {initials(card.system_name || card.name)}
        </span>
        <div className="min-w-0 flex-1">
          <p className="truncate text-[0.9375rem] font-semibold leading-tight" title={card.name}>{card.name}</p>
          <p className="t-caption truncate leading-tight"><bdi dir="ltr">{card.slug}</bdi></p>
        </div>
        <span
          className="inline-flex shrink-0 items-center gap-1.5 rounded-full px-2 py-0.5 text-[0.8125rem] font-medium"
          style={{ color: HEALTH_COLOR[card.health], background: `color-mix(in srgb, ${HEALTH_COLOR[card.health]} 12%, transparent)` }}
          title={t(`orgBoard.healthTip.${card.health}`)}
          data-testid="org-health-state"
        >
          <span aria-hidden className="size-1.5 rounded-full" style={{ background: HEALTH_COLOR[card.health] }} />
          {t(`orgBoard.healthState.${card.health}`)}
        </span>
        <span className="shrink-0 text-[0.8125rem] tabular-nums text-[var(--color-ink-muted)]" dir="ltr" title={`${t('orgBoard.seats')}: ${card.seats.used} / ${card.seats.limit ?? t('orgBoard.unlimited')}`} data-testid="org-seat-ring">
          {card.seats.used}/{card.seats.limit ?? '∞'}
        </span>
      </div>

      <div className="flex min-w-0 flex-wrap items-center gap-1">
        <span className="inline-flex items-center gap-1.5 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem] font-medium" data-testid="org-plan-chip">
          <span aria-hidden className="size-2 rounded-full" style={{ background: planColor }} />
          {card.plan.name ?? card.plan.key}
        </span>
        <span
          className="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[0.8125rem] font-medium"
          style={{ color: RENEWAL_COLOR[r.state], background: `color-mix(in srgb, ${RENEWAL_COLOR[r.state]} 12%, transparent)` }}
          title={r.ends_at ? new Date(r.ends_at).toLocaleDateString(lang === 'ar' ? 'ar-SA' : 'en-GB') : undefined}
          data-testid="org-renewal-chip"
        >
          <Clock className="size-3" aria-hidden />
          {r.kind === 'trial' ? `${t('orgBoard.trial')} · ` : ''}{renewalLabel}
        </span>
        {card.reasons && card.reasons.length > 0 && (
          <span className="contents" data-testid={`org-reasons-${card.slug}`}>
            {card.reasons.map((reason) => (
              <span key={reason} className="rounded-full bg-[var(--color-warning-soft,var(--color-chrome-fill))] px-2 py-0.5 text-[0.8125rem] font-semibold text-[var(--color-warning)]" data-testid={`org-reason-${reason}`}>{t(`orgBoard.reason.${reason}`)}</span>
            ))}
          </span>
        )}
      </div>

      <div className="flex min-w-0 flex-wrap items-center justify-between gap-1.5" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
        <button type="button" aria-expanded={more} onClick={() => setMore(!more)} data-testid={`org-more-${card.slug}`} className="pressable inline-flex items-center gap-1 rounded-full px-1.5 py-0.5 text-[0.8125rem] text-[var(--color-ink-muted)]">
          <ChevronDown className={cn('size-3.5 transition-transform', more && 'rotate-180')} aria-hidden />
          {card.last_lead_at ? `${t('orgBoard.lastLead')} ${formatLastSeen(card.last_lead_at, lang)}` : t('orgBoard.noLead')}
        </button>
        <div className="flex shrink-0 flex-wrap items-center gap-1">
          {(card.failed_jobs ?? 0) > 0 && (retryAsk ? (
            <>
              <Button size="sm" variant="danger" loading={retryJobs.isPending} icon={<Check className="size-4" />} onClick={() => retryJobs.mutate()} data-testid={`org-retry-confirm-${card.slug}`}>
                {t('orgBoard.retryFailedConfirm', { count: Math.min(card.failed_jobs ?? 0, 50) })}
              </Button>
              <Button size="sm" variant="ghost" aria-label={t('common.cancel')} icon={<X className="size-4" />} onClick={() => setRetryAsk(false)} />
            </>
          ) : (
            <Button size="sm" variant="secondary" icon={<RotateCcw className="size-4" />} onClick={() => setRetryAsk(true)} data-testid={`org-retry-${card.slug}`}>
              {t('orgBoard.retryFailed')} · {card.failed_jobs}
            </Button>
          ))}
          {confirming ? (
            <>
              <Button size="sm" variant="danger" loading={toggle.isPending} icon={<Check className="size-4" />} onClick={() => toggle.mutate(false)} data-testid={`org-suspend-confirm-${card.slug}`}>
                {t('orgBoard.confirmSuspend')}
              </Button>
              <Button size="sm" variant="ghost" aria-label={t('common.cancel')} icon={<X className="size-4" />} onClick={() => setConfirming(false)} />
            </>
          ) : card.is_active ? (
            <Button size="sm" variant="ghost" title={t('orgBoard.suspendTip')} icon={<Pause className="size-4" />} onClick={() => setConfirming(true)} data-testid={`org-suspend-${card.slug}`}>
              {t('orgBoard.suspend')}
            </Button>
          ) : (
            <Button size="sm" variant="secondary" title={t('orgBoard.resumeTip')} loading={toggle.isPending} icon={<Play className="size-4" />} onClick={() => toggle.mutate(true)} data-testid={`org-resume-${card.slug}`}>
              {t('orgBoard.resume')}
            </Button>
          )}
        </div>
      </div>

      {more && (
        <div className="flex items-center gap-3 border-t border-[var(--color-border)] pt-2" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()} data-testid={`org-detail-${card.slug}`}>
          <SeatRing used={card.seats.used} limit={card.seats.limit} label={t('orgBoard.seats')} unlimited={t('orgBoard.unlimited')} />
          <div className="min-w-0 flex-1 space-y-1.5">
            {USAGE_KEYS.map((key) => (
              <UsageLine key={key} label={t(`orgBoard.usage.${key}`)} used={card.usage[key].used} limit={card.usage[key].limit} unlimited={t('orgBoard.unlimited')} lang={lang} />
            ))}
          </div>
          <Pulse values={card.pulse} label={t('orgBoard.pulse')} color={card.is_active ? 'var(--brand)' : 'var(--color-ink-subtle)'} />
        </div>
      )}
    </Card>
  )
}

/** Seats taken against the allowance; red past it. No limit means the ring stays empty and says so, never a made-up share. */
function SeatRing({ used, limit, label, unlimited }: { used: number; limit: number | null; label: string; unlimited: string }) {
  const R = 20
  const C = 2 * Math.PI * R
  const share = limit && limit > 0 ? Math.min(1, used / limit) : 0
  const over = limit !== null && used > limit
  const color = over ? 'var(--color-danger)' : limit !== null && used === limit ? 'var(--color-warning)' : 'var(--brand)'

  return (
    <span className="relative inline-grid size-14 shrink-0 place-items-center" title={`${label}: ${used} / ${limit ?? unlimited}`} data-testid="org-seat-ring">
      <svg viewBox="0 0 48 48" className="absolute inset-0 -rotate-90" aria-hidden>
        <circle cx="24" cy="24" r={R} fill="none" strokeWidth="5" stroke="var(--color-surface-sunken)" />
        {share > 0 && <circle cx="24" cy="24" r={R} fill="none" strokeWidth="5" strokeLinecap="round" stroke={color} strokeDasharray={`${share * C} ${C}`} />}
      </svg>
      <span className="tabular text-[0.8125rem] font-semibold leading-none">
        {used}<span className="text-[var(--color-ink-subtle)]">/{limit ?? '∞'}</span>
      </span>
    </span>
  )
}

function UsageLine({ label, used, limit, unlimited, lang }: { label: string; used: number; limit: number | null; unlimited: string; lang: string }) {
  const share = limit && limit > 0 ? Math.min(1, used / limit) : 0
  const over = limit !== null && used > limit
  const near = limit !== null && !over && share >= 0.8
  return (
    <div className="min-w-0" title={`${label}: ${formatNumber(used, lang)} / ${limit === null ? unlimited : formatNumber(limit, lang)}`}>
      <div className="flex items-baseline justify-between gap-2 text-[0.75rem] leading-tight">
        <span className="truncate text-[var(--color-ink-muted)]">{label}</span>
        <span className="tabular shrink-0 font-medium">{formatNumber(used, lang)}<span className="text-[var(--color-ink-subtle)]">/{limit === null ? '∞' : formatNumber(limit, lang)}</span></span>
      </div>
      <span className="mt-0.5 block h-1 overflow-hidden rounded-full bg-[var(--color-surface-sunken)]">
        <span
          className="block h-full rounded-full"
          style={{ width: `${Math.max(share > 0 ? 4 : 0, Math.round(share * 100))}%`, background: over ? 'var(--color-danger)' : near ? 'var(--color-warning)' : 'var(--brand)' }}
        />
      </span>
    </div>
  )
}

/** Fourteen days of inbound, one bar a day, the tallest day filling the height. */
function Pulse({ values, label, color }: { values: number[]; label: string; color: string }) {
  const peak = Math.max(1, ...values)
  return (
    <span className="flex h-7 items-end gap-0.5" title={label} role="img" aria-label={`${label}: ${values.join(', ')}`} data-testid="org-pulse">
      {values.map((v, i) => (
        <span
          key={i}
          className="block w-1.5 rounded-sm"
          style={{ height: `${v === 0 ? 8 : Math.max(18, Math.round((v / peak) * 100))}%`, background: v === 0 ? 'var(--color-surface-sunken)' : color }}
        />
      ))}
    </span>
  )
}

