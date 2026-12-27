import { useMemo, useState } from 'react'
import { cn } from '@/lib/cn'
import { useQuery } from '@tanstack/react-query'
import { HelpCircle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { platformColor } from '@/components/charts'
import { FilterChips, FunnelBoard, Hint, OptionChips, RankedRingBoard, TrendsBoard, ChangePill, pctChange, type FunnelBoardStage, type RankedRow, type TrendRow } from '@/components/boards'
import { CompactList, EmptyState, ErrorState, MetricPill, Skeleton } from '@/components/ui'
import { fetchCentre, type CampaignBoardRow, type Channel, type TrackingLink } from '@/features/tracking'
import { formatMoneyCompact, formatNumber } from '@/lib/format'
import { funnelStages, leadRate, linkState, needsAction, unknownShare } from '@/lib/linkCentre'
import { leadsHref } from '@/lib/linkLists'
import { Link } from 'react-router-dom'
import { WeakestPanel } from './WeakestPanel'
import { CHANNEL_PLATFORM } from './channels'
import { CampaignBoard } from './CampaignBoard'
import type { LinkCardActions } from './LinkStateCard'
import { LinkRow } from './LinkRow'

const colorOf = (c: Channel) => (CHANNEL_PLATFORM[c] ? platformColor(CHANNEL_PLATFORM[c]) : platformColor(c))

type StateFilter = '' | 'live' | 'attention' | 'paused'

/**
 * The links centre as ONE board: the period against the one before, the funnel from the first tap to the result with its
 * biggest leak, the ranked ring of links, and a card per link in the state's colour. Channel and state chips narrow the
 * funnel (on the server), the ranking and the cards together, so the number and the list it opens never disagree. Leads no
 * link can claim are drawn apart as "unknown" — never folded into a link, never hidden.
 */
const CHANNEL_LABEL = (k: string, t: (key: string, o?: Record<string, unknown>) => string) => t(`tracking.channels.${k}`, { defaultValue: k })

export function LinksBoard({ links, campaigns, days, canMoney, canEdit, actionsFor, onOpenAnalytics, quick, onCreateFor }: {
  links: TrackingLink[]
  campaigns?: CampaignBoardRow[]
  days: number
  canMoney: boolean
  canEdit: boolean
  actionsFor: (link: TrackingLink) => LinkCardActions
  onOpenAnalytics?: (id: string) => void
  quick?: React.ReactNode
  /** Opens the create flow for one channel: the single action of the "no link" decision card. */
  onCreateFor?: (channel: string) => void
}) {
  const { t, i18n } = useTranslation()
  const [channel, setChannel] = useState('')
  const [stateFilter, setStateFilter] = useState<StateFilter>('')
  const [view, setView] = useState<'links' | 'campaigns'>('links')
  const [deck, setDeck] = useState<'funnel' | 'trends' | 'ranked'>('funnel')
  const centre = useQuery({ queryKey: ['tracking-centre', days, channel], queryFn: () => fetchCentre(days, channel || undefined), staleTime: 30_000 })
  const num = (n: number | null | undefined) => (typeof n === 'number' ? formatNumber(n, i18n.language) : '—')

  const channels = useMemo(() => Array.from(new Set(links.map((l) => l.channel))), [links])

  const visible = useMemo(() => links.filter((l) => {
    if (channel && l.channel !== channel) return false
    const s = linkState(l)
    if (stateFilter === 'live') return l.is_live
    if (stateFilter === 'paused') return !l.is_active
    if (stateFilter === 'attention') return needsAction(s)

    return true
  }), [links, channel, stateFilter])

  const c = centre.data
  // The server counts every link of the workspace; the loaded page (at most 300 links) is only what the cards below draw.
  const attention = c?.states?.attention ?? links.filter((l) => needsAction(linkState(l))).length

  // Every figure that counts leads opens the list it names: the same period, the same channel, the same funnel step.
  const scope = c ? { channel: channel || undefined, range: c.range } : null
  const open = (key: string) => (scope ? leadsHref(scope, key) : null)
  const weak = c?.weakest?.link ?? null
  const weakCampaign = c?.weakest?.campaign ?? null

  const stages: FunnelBoardStage[] = c ? funnelStages(c.funnel).map((r) => ({ key: r.key, label: t(`hub.funnel.step.${r.key}`), count: r.count, href: open(r.key) ?? undefined })) : []
  const trendRows: TrendRow[] = c ? [
    { key: 'clicks', label: t('tracking.stat.clicks'), current: c.counts.clicks, previous: c.previous.clicks, format: (v) => formatNumber(v, i18n.language) },
    { key: 'visitors', label: t('hub.analytics.count.unique_visitors'), current: c.counts.unique_visitors, previous: c.previous.unique_visitors, format: (v) => formatNumber(v, i18n.language) },
    { key: 'leads', label: t('tracking.stat.leads'), href: open('leads'), current: c.counts.leads, previous: c.previous.leads, format: (v) => formatNumber(v, i18n.language) },
    { key: 'rate', label: t('linkCentre.centre.rate'), current: leadRate(c.counts.clicks, c.counts.leads), previous: leadRate(c.previous.clicks, c.previous.leads), format: (v) => `${v < 10 ? v.toFixed(1) : Math.round(v)}%` },
    { key: 'qualified', label: t('hub.analytics.count.qualified'), href: open('qualified'), current: c.counts.qualified, previous: c.previous.qualified, format: (v) => formatNumber(v, i18n.language) },
    { key: 'won', label: t('tracking.stat.won'), href: open('won'), current: c.counts.won, previous: c.previous.won, format: (v) => formatNumber(v, i18n.language) },
    ...(canMoney && c.counts.revenue !== null && c.counts.revenue !== undefined ? [{ key: 'revenue', label: t('tracking.stat.revenue'), current: c.counts.revenue, previous: c.previous.revenue, format: (v: number) => formatMoneyCompact(v, 'SAR', i18n.language) }] : []),
    { key: 'whatsapp', label: t('linkCentre.centre.waClicks'), current: c.counts.whatsapp, previous: c.previous.whatsapp, format: (v) => formatNumber(v, i18n.language) },
  ] : []

  const rows: RankedRow[] = visible.map((l) => ({
    key: l.id, label: l.name, color: colorOf(l.channel),
    values: { clicks: l.stats.clicks, leads: l.stats.leads, won: l.stats.won, rate: leadRate(l.stats.clicks, l.stats.leads) },
  }))
  const share = c ? unknownShare(c.unknown) : null
  const sparks = c?.sparks ?? {}
  const unlinked = c?.unknown.sources?.find((x) => !x.has_link && x.platform !== 'unknown')

  return (
    <div className="space-y-3" data-testid="links-board">
      {quick && <div className="max-sm:hidden">{quick}</div>}

      <div className="flex min-w-0 flex-wrap items-center justify-between gap-2 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-2" data-testid="links-filters">
        <FilterChips label={t('tracking.channel')} allLabel={t('common.all')} value={channel} onChange={setChannel} testId="links-channel"
          options={channels.map((k) => ({ key: k, label: t(`tracking.channels.${k}`), color: colorOf(k) }))} />
        {(campaigns?.length ?? 0) > 0 && (
          <OptionChips label={t('linkCentre.board.title')} testId="links-view" value={view} onChange={(k) => setView(k as 'links' | 'campaigns')} options={[{ key: 'links', label: t('linkCentre.board.view.links') }, { key: 'campaigns', label: t('linkCentre.board.view.campaigns') }]} />
        )}
        <OptionChips label={t('tracking.status')} testId="links-state" value={stateFilter} onChange={(k) => setStateFilter(k as StateFilter)}
          options={[
            { key: '', label: t('common.all') },
            { key: 'live', label: t('tracking.live') },
            { key: 'attention', label: `${t('linkCentre.centre.attention')}${attention > 0 ? ` · ${attention}` : ''}` },
            { key: 'paused', label: t('tracking.off') },
          ]} />
      </div>

      {c && (
        <WeakestPanel weak={weak} campaign={weakCampaign} range={c.range} canEdit={canEdit} actions={(id) => { const l = links.find((x) => x.id === id); return l ? actionsFor(l) : null }}
          onAnalytics={onOpenAnalytics} onShowCampaigns={campaigns && campaigns.length > 0 ? () => setView('campaigns') : undefined} />
      )}

      {/* Below lg the funnel, the trends and the ranking are one panel switched by chips; the three stay mounted. */}
      {links.length > 0 && (
        <OptionChips
          label={t('linkCentre.board.title')}
          testId="links-deck"
          className="lg:hidden"
          value={deck}
          onChange={(k) => setDeck(k as 'funnel' | 'trends' | 'ranked')}
          options={[{ key: 'funnel', label: t('tracking.deck.funnel') }, { key: 'trends', label: t('tracking.deck.trends') }, { key: 'ranked', label: t('tracking.deck.ranked') }]}
        />
      )}

      <div className="grid min-w-0 gap-3 xl:grid-cols-2">
        <section className={cn('min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3', deck !== 'funnel' && 'max-lg:hidden')} data-testid="links-funnel">
          {centre.isLoading ? <Skeleton className="h-56" /> : centre.isError || !c ? <ErrorState onRetry={() => void centre.refetch()} /> : (
            <div className="space-y-2">
              <FunnelBoard stages={stages} />
              <div className="flex min-w-0 flex-wrap items-center gap-1.5" data-testid="links-unknown">
                <Link to={c.unknown.leads > 0 ? `/leads?touched=0&date_from=${c.range.from}&date_to=${c.range.to}` : '#'} onClick={(e) => { if (c.unknown.leads === 0) e.preventDefault() }} className="min-w-0" data-testid="unknown-open">
                  <MetricPill tone={share !== null && share > 40 ? 'warn' : 'neutral'} icon={HelpCircle} label={t('linkCentre.centre.unknown')} value={num(c.unknown.leads)} testId="unknown-leads" />
                </Link>
                {share !== null && <MetricPill label={t('linkCentre.centre.unknownShare')} value={`${Math.round(share)}%`} testId="unknown-share" />}
                <ChangePill change={pctChange(c.unknown.leads, c.unknown.previous)} invert />
                <Hint text={t('linkCentre.centre.unknownTip')} />
              </div>
              {unlinked && (
                <div className="flex min-w-0 flex-wrap items-center gap-2 rounded-[var(--radius-card)] bg-[var(--color-warn-soft,var(--color-surface-2))] p-2" data-testid="no-link-decision">
                  <span className="min-w-0 truncate text-sm font-semibold" title={t('linkCentre.centre.noLinkSource', { source: unlinked.platform, count: unlinked.leads })}>
                    {t('linkCentre.centre.noLinkSource', { source: CHANNEL_LABEL(unlinked.platform, t), count: unlinked.leads })}
                  </span>
                  {canEdit && onCreateFor && (
                    <button type="button" className="btn btn-primary btn-sm ms-auto" data-testid="no-link-create" onClick={() => onCreateFor(unlinked.platform)}>{t('linkCentre.centre.createFor')}</button>
                  )}
                </div>
              )}
            </div>
          )}
        </section>

        <section className={cn('min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3', deck !== 'trends' && 'max-lg:hidden')} data-testid="links-trends">
          {centre.isLoading ? <Skeleton className="h-56" /> : c ? <TrendsBoard rows={trendRows} currentLabel={t('dashboard.lastDays', { count: days })} previousLabel={t('linkCentre.centre.before')} /> : null}
        </section>
      </div>

      {links.length === 0 ? null : (
        <section className={cn('min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3', deck !== 'ranked' && 'max-lg:hidden')} data-testid="links-ranked">
          <RankedRingBoard rows={rows} initialMetric="leads" testId="links-ring" metrics={[
            { key: 'leads', label: t('tracking.stat.leads'), format: (v) => formatNumber(v, i18n.language) },
            { key: 'clicks', label: t('tracking.stat.clicks'), format: (v) => formatNumber(v, i18n.language) },
            { key: 'won', label: t('tracking.stat.won'), format: (v) => formatNumber(v, i18n.language) },
            { key: 'rate', label: t('linkCentre.centre.rate'), additive: false, format: (v) => `${v < 10 ? v.toFixed(1) : Math.round(v)}%` },
          ]} />
        </section>
      )}

      {view === 'campaigns' && campaigns ? (
        <CampaignBoard rows={campaigns} links={links} actionsFor={actionsFor} canEdit={canEdit} sparks={sparks} />
      ) : visible.length === 0 ? (
        <EmptyState title={t('linkCentre.centre.noneTitle')} body="" />
      ) : (
        <CompactList testId="link-list">
          {visible.map((l) => <LinkRow key={l.id} days={days} link={l} spark={sparks[l.id]} actions={actionsFor(l)} canEdit={canEdit} />)}
        </CompactList>
      )}
    </div>
  )
}
