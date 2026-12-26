import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { AlertTriangle, CheckCircle2, Plug, Wrench } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilterChips } from '@/components/boards/FilterChips'
import { RecommendedActionList } from '@/components/insights/RecommendedActionList'
import { can, useAuth } from '@/stores/auth'
import { ProviderMark } from '@/components/integrations/ProviderMark'
import { StateFlowCard, StateRibbon } from '@/components/status'
import { BoardCard, ErrorState, PageHeader, SkeletonCards } from '@/components/ui'
import type { ConnState } from '@/features/connState'
import { fetchDataQuality, type QualityBreakdownRow, type QualityCheck } from '@/features/dataQuality'
import { categoryOfRequest } from '@/features/integrationCommand'
import { useApiError } from '@/hooks/useApiError'
import { formatDateTime, formatNumber } from '@/lib/format'
import { AttributionGapsBoard } from '@/components/quality/AttributionGapsBoard'
import { RepairBoard } from '@/components/quality/RepairBoard'
import { platformColor } from '@/components/charts'

/**
 * What is quietly wrong with the data the workspace is paying to collect.
 *
 * Every number here cost money that has already been spent: a lead with an
 * unreachable phone is a click nobody can call, and a lead with no campaign is
 * a click whose source can never be credited — so the campaign worth scaling
 * cannot be identified and the one wasting budget cannot be stopped.
 *
 * Each card is a link. A dashboard number nobody can act on is a number people
 * learn to scroll past, and the whole value of this screen is that the count
 * and the work are one click apart.
 */
export function DataQualityPage() {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const translateError = useApiError()
  const [group, setGroup] = useState('')

  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ['data-quality'],
    queryFn: fetchDataQuality,
  })

  if (isError) {
    return (
      <div className="space-y-6">
        <PageHeader title={t('dataQuality.title')} />
        <ErrorState message={`${t(`icmd.cat.${categoryOfRequest(error)}`)} — ${translateError(error)}`} onRetry={() => void refetch()} />
      </div>
    )
  }

  const checks = data?.checks ?? []
  const groups = Array.from(new Set(checks.map((c) => c.group).filter((g): g is NonNullable<QualityCheck['group']> => Boolean(g))))
  const shown = checks.filter((c) => group === '' || c.group === group)
  const broken = checks.filter((c) => c.count > 0).length
  const states = (data?.integrations ?? []).map((i) => (i.healthy ? 'connected' : 'error') as ConnState)

  return (
    <div className="space-y-4">
      <PageHeader
        title={t('dataQuality.title')}
        subtitle={data ? (data.total_issues === 0 ? t('dataQuality.allClear') : t('dataQuality.issueCount', { count: data.total_issues })) : undefined}
      />

      {can.has(user, 'analytics.view') && <RecommendedActionList />}

      {data && (
        <section className="grid gap-2 [grid-template-columns:repeat(auto-fit,minmax(min(12rem,100%),1fr))]" data-testid="quality-summary">
          <div className="flex items-center gap-3 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]">
            <span className="grid size-11 shrink-0 place-items-center rounded-full" style={{ background: broken === 0 ? 'var(--brand-soft)' : 'color-mix(in srgb, var(--color-danger) 12%, transparent)', color: broken === 0 ? 'var(--brand)' : 'var(--color-danger)' }}>
              {broken === 0 ? <CheckCircle2 className="size-5" aria-hidden /> : <AlertTriangle className="size-5" aria-hidden />}
            </span>
            <span className="min-w-0">
              <span className="block text-[1.5rem] font-extrabold tabular-nums leading-tight" data-testid="quality-broken">{broken}/{checks.length}</span>
              <span className="block truncate text-[0.8125rem] text-[var(--color-ink-muted)]">{t('dataQuality.checksBroken')}</span>
            </span>
          </div>
          <div className="flex items-center gap-3 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]">
            <span className="grid size-11 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]"><Plug className="size-5" aria-hidden /></span>
            <span className="min-w-0">
              <span className="block text-[1.5rem] font-extrabold tabular-nums leading-tight">{data.total_leads === 0 ? '—' : formatNumber(data.total_leads, i18n.language)}</span>
              <span className="block truncate text-[0.8125rem] text-[var(--color-ink-muted)]">{t('dataQuality.leadsChecked')}</span>
            </span>
          </div>
          <div className="min-w-0 sm:col-span-2">
            <StateRibbon states={states} value="" onChange={() => undefined} testId="quality-sources-ribbon" />
          </div>
        </section>
      )}

      <RepairBoard />
      <AttributionGapsBoard />

      {groups.length > 1 && (
        <FilterChips label={t('dataQuality.group')} allLabel={t('common.all')} value={group} onChange={setGroup} testId="quality-group"
          options={groups.map((g) => ({ key: g, label: `${t(`dataQuality.groupName.${g}`)} · ${checks.filter((c) => c.group === g && c.count > 0).length}` }))} />
      )}

      {isLoading ? (
        <SkeletonCards count={6} />
      ) : (
        <>
          <section className="grid auto-rows-fr gap-2 [grid-template-columns:repeat(auto-fit,minmax(min(19rem,100%),1fr))]" data-testid="quality-checks">
            {shown.map((check) => (
              <QualityCard key={check.key} check={check} total={data?.total_leads ?? 0} />
            ))}
          </section>

          {/*
            A broken connection does not announce itself: leads simply stop
            arriving, and a quiet morning looks exactly like a slow one.
          */}
          {data && data.integrations.length > 0 && (
            <section className="space-y-2" data-testid="integration-health">
              <h2 className="t-h3 flex items-center gap-2"><Plug className="size-4" aria-hidden />{t('dataQuality.integrations')}</h2>
              <ul className="grid auto-rows-fr gap-2 [grid-template-columns:repeat(auto-fit,minmax(min(19rem,100%),1fr))]">
                {data.integrations.map((integration) => (
                  <StateFlowCard
                    key={integration.id}
                    state={integration.healthy ? 'connected' : 'error'}
                    mark={<ProviderMark provider={integration.provider} />}
                    title={integration.name}
                    happened={{
                      text: integration.last_synced_at ? t('dataQuality.lastSync', { when: formatDateTime(integration.last_synced_at, i18n.language) }) : t('dataQuality.neverSynced'),
                    }}
                    required={integration.healthy ? undefined : { text: integration.last_error ?? t(`dataQuality.status.${integration.status}`, { defaultValue: integration.status }) }}
                    foot={<Link to="/integrations" className="pressable inline-flex min-h-7 items-center text-[0.875rem] font-semibold text-[var(--brand)]">{t('dataQuality.openIntegration')}</Link>}
                  />
                ))}
              </ul>
            </section>
          )}
        </>
      )}
    </div>
  )
}

function QualityCard({ check, total: leadTotal }: { check: QualityCheck; total: number }) {
  const { t, i18n } = useTranslation()
  const clean = check.count === 0
  const query = new URLSearchParams(check.filter).toString()
  // A check about sources is out of the sources, not out of the leads.
  const total = check.total ?? leadTotal
  const target = check.fix?.kind === 'integrations' && check.fix.to ? check.fix.to : `/leads?${query}`
  const unit = check.fix?.kind === 'integrations' ? 'sources' : 'leads'
  // The share, not only the count: ten leads with no campaign is a quarter of a small workspace and a rounding error in a large one.
  const share = total > 0 ? (check.count / total) * 100 : null

  const rowBody = (row: QualityBreakdownRow) => (
    <>
      <span className="size-2 shrink-0 rounded-full" style={{ background: platformColor(row.provider ?? row.key) }} aria-hidden />
      <span className="truncate">{row.label ?? t(`platforms.${row.key}`, { defaultValue: row.key })}</span>
      {row.count !== undefined && <span className="tabular-nums text-[var(--color-ink-muted)]">{row.count}</span>}
      {row.minutes != null && <span className="tabular-nums text-[var(--color-ink-muted)]">{formatLag(row.minutes, t)}</span>}
    </>
  )

  const card = (
    <BoardCard
      testId={`check-${check.key}-card`}
      tone={clean ? 'good' : 'bad'}
      icon={clean ? CheckCircle2 : AlertTriangle}
      title={t(`dataQuality.check.${check.key}`)}
      /*
        The count is addressable on its own: a test reading the whole card for the first run of digits read "10" and
        "10 عملاء من 43" as 1010 once.
      */
      figure={<span data-testid={`check-${check.key}-count`}>{check.count}</span>}
      share={clean ? null : share}
      what={clean ? t('dataQuality.allClear') : (
        <span className="flex min-w-0 flex-col gap-1">
          <span title={t(`dataQuality.why.${check.key}`)}>{t(`dataQuality.why.${check.key}`)}</span>
          {share !== null && (
            <span className="tabular-nums text-[var(--color-ink-subtle)]">
              {t(unit === 'sources' ? 'dataQuality.shareOfSources' : 'dataQuality.shareOfLeads', { count: check.count, total: formatNumber(total, i18n.language), percent: share >= 1 ? Math.round(share) : share.toFixed(1) })}
            </span>
          )}
        </span>
      )}
      whatIcon={clean ? CheckCircle2 : AlertTriangle}
      decision={clean ? '—' : check.fix ? (
        <span data-testid={`check-${check.key}-fix`} data-fix={check.fix.kind} className="font-semibold text-[var(--brand)]">{t(`dataQuality.fix.${check.key}`)}</span>
      ) : '—'}
      decisionIcon={clean ? undefined : Wrench}
      foot={!clean && check.breakdown && check.breakdown.length > 0 ? (
        <ul className="flex min-w-0 flex-wrap gap-1 font-normal" data-testid={`check-${check.key}-breakdown`}>
          {check.breakdown.map((row) => (
            <li key={row.key} className="relative z-10 min-w-0 max-w-full">
              {/* A failing or silent source is one press from its own fix: its drawer opens on the integrations screen. */}
              {sourceFix(check, row) ? (
                <Link to={sourceFix(check, row)!} data-testid={`check-${check.key}-fix-${row.provider ?? row.key}`} className="pressable inline-flex min-h-7 min-w-0 max-w-full items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem]" title={row.label ?? row.key}>{rowBody(row)}</Link>
              ) : (
                <span className="inline-flex min-w-0 max-w-full items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem]" title={row.label ?? row.key}>{rowBody(row)}</span>
              )}
            </li>
          ))}
        </ul>
      ) : undefined}
    />
  )

  // Nothing wrong means nothing to open: a link to an empty list is a dead end dressed up as an action.
  if (clean) return <div data-testid={`check-${check.key}`} className="min-w-0">{card}</div>

  // A card of sources has links of its own inside it (one per source), so the card's link lies beneath them instead of around them.
  if (check.fix?.kind === 'integrations' && (check.breakdown?.length ?? 0) > 0) {
    return (
      <div className="relative block min-w-0 transition hover:opacity-95">
        {card}
        <Link to={target} data-testid={`check-${check.key}`} aria-label={t(`dataQuality.check.${check.key}`)} className="absolute inset-0 z-0 rounded-[inherit]" />
      </div>
    )
  }

  return <Link to={target} data-testid={`check-${check.key}`} className="block min-w-0 transition hover:opacity-95">{card}</Link>
}

/** Where a failing or silent source is fixed: its own drawer on the integrations screen, opened by the address. */
function sourceFix(check: QualityCheck, row: QualityBreakdownRow): string | null {
  return check.fix?.kind === 'integrations' && row.provider ? `/integrations?open=${encodeURIComponent(row.provider)}` : null
}

/** How long a source has been quiet, in the largest whole unit: never a bare number of minutes. */
function formatLag(minutes: number, t: (key: string, o?: Record<string, unknown>) => string): string {
  if (minutes >= 1440) return t('dataQuality.lag.days', { count: Math.floor(minutes / 1440) })
  if (minutes >= 60) return t('dataQuality.lag.hours', { count: Math.floor(minutes / 60) })
  return t('dataQuality.lag.minutes', { count: minutes })
}
