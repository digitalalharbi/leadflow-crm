import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { FileText, HandCoins, Link2, Pencil, Plus } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Badge, BoardCard, BoardGrid, Button, Card, CardBody, EmptyState, ErrorState, PageHeader, Skeleton } from '@/components/ui'
import { FilterChips, OptionChips } from '@/components/boards/FilterChips'
import { RingProgress, brandRamp } from '@/components/visual'
import { RankedRingBoard, type RankedRow } from '@/components/boards/RankedRingBoard'
import { LinkDrawer } from '@/components/tracking/LinkDrawer'
import { PartnerDrawer } from '@/components/partners/PartnerDrawer'
import { PartnerStatementDrawer } from '@/components/partners/PartnerStatementDrawer'
import { fetchPartners, PARTNER_TYPES, type Partner, type PartnerType } from '@/features/partners'
import { formatLastSeen, formatMoneyCompact, formatNumber } from '@/lib/format'
import { can, useAuth } from '@/stores/auth'
import { percentOf } from '@/components/boards/boardMath'

/**
 * Partners: the people outside the team who bring customers — brokers, influencers, affiliates,
 * outside agents. Each has links of their own (and QR codes), and each is credited with the leads
 * their link reached first, all the way down the funnel to what a sale was worth and what is owed.
 */
export function PartnersPage() {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const canEdit = can.has(user, 'partners.edit')
  const canCreate = can.has(user, 'partners.create')
  const seesRevenue = can.has(user, 'revenue.view')

  const [type, setType] = useState<'' | PartnerType>('')
  const [days, setDays] = useState(90)
  const [allShown, setAllShown] = useState(false)
  const [editing, setEditing] = useState<Partner | 'new' | null>(null)
  const [linkFor, setLinkFor] = useState<Partner | null>(null)
  const [statementFor, setStatementFor] = useState<Partner | null>(null)

  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['partners', days], queryFn: () => fetchPartners(days) })
  const partners = (data?.partners ?? []).filter((p) => !type || p.type === type)

  const money = (v: number | null | undefined) => formatMoneyCompact(v ?? null, 'SAR', i18n.language)
  const ramp = brandRamp(Math.max(3, partners.length))

  return (
    <>
      <PageHeader
        title={t('partners.title')}
        subtitle={t('partners.subtitle')}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <FilterChips label={t('partners.type')} value={type} onChange={(k) => setType(k as '' | PartnerType)} allLabel={t('partners.allTypes')} testId="partner-type-filter"
              options={PARTNER_TYPES.map((p) => ({ key: p, label: t(`partners.types.${p}`) }))} />
            <OptionChips label={t('common.date')} value={String(days)} onChange={(k) => setDays(Number(k))} testId="partner-range"
              options={[30, 90, 365].map((d) => ({ key: String(d), label: t('dashboard.lastDays', { count: d }) }))} />
            {canCreate && <Button icon={<Plus className="size-4" />} onClick={() => setEditing('new')} data-testid="new-partner">{t('partners.new')}</Button>}
          </div>
        }
      />

      {isError ? (
        <Card><ErrorState onRetry={() => void refetch()} /></Card>
      ) : isLoading ? (
        <Skeleton className="h-48" />
      ) : partners.length === 0 ? (
        <Card><CardBody><EmptyState icon={<HandCoins className="size-6" />} title={t('partners.emptyTitle')} body={t('partners.emptyBody')} /></CardBody></Card>
      ) : (
        <>
        {partners.length > 1 && (
          <Card className="mb-3" data-testid="partners-board">
            <CardBody>
              {/* The partners side by side: one ring and ranked list, the chips choose the measure; a click opens the partner's leads. */}
              <RankedRingBoard
                testId="partners-ranking"
                initialMetric="leads"
                rows={partners.map((p, index): RankedRow => ({
                  key: p.id,
                  label: p.name,
                  color: ramp[index % ramp.length],
                  values: {
                    clicks: p.stats.clicks, leads: p.stats.leads, won: p.stats.won,
                    rate: percentOf(p.stats.won, p.stats.leads),
                    ...(seesRevenue ? { revenue: p.stats.revenue } : {}),
                  },
                }))}
                metrics={[
                  { key: 'leads', label: t('partners.stat.leads'), format: (v) => formatNumber(v, i18n.language) },
                  { key: 'won', label: t('partners.stat.won'), format: (v) => formatNumber(v, i18n.language) },
                  { key: 'clicks', label: t('partners.stat.clicks'), format: (v) => formatNumber(v, i18n.language) },
                  ...(seesRevenue ? [{ key: 'revenue', label: t('partners.revenue'), format: money }] : []),
                  { key: 'rate', label: t('partners.wonRate'), format: (v) => `${v}%`, additive: false },
                ]}
              />
            </CardBody>
          </Card>
        )}
        <BoardGrid as="ul" min="19rem" testId="partner-list" className="list-none p-0">
          {partners.map((partner, index) => {
            const s = partner.stats
            const rate = percentOf(s.won, s.leads)
            const hasMoney = seesRevenue
            const tone = !partner.is_active ? 'neutral' : s.leads === 0 ? 'warn' : rate !== null && rate >= 10 ? 'good' : 'neutral'

            return (
              <BoardCard
                key={partner.id}
                className={!allShown && index >= 2 ? 'max-sm:!hidden' : undefined}
                as="li"
                testId={`partner-${partner.id}`}
                tone={tone}
                title={partner.name}
                subtitle={[partner.company, partner.contact_name].filter(Boolean).join(' · ') || undefined}
                mark={
                  <RingProgress value={rate ?? 0} size={40} thickness={5} tone={rate !== null && rate >= 10 ? 'good' : 'neutral'} label={t('partners.wonRate')}>
                    <span className="text-[0.75rem] font-extrabold tabular-nums" dir="ltr">{rate === null ? '—' : `${rate}%`}</span>
                  </RingProgress>
                }
                badge={<span className="flex flex-col items-end gap-1"><Badge tone="info">{t(`partners.types.${partner.type}`)}</Badge>{!partner.is_active && <Badge tone="neutral">{t('common.inactive')}</Badge>}</span>}
                what={
                  <dl className="grid w-full grid-cols-3 gap-1 text-center" data-testid="partner-funnel">
                    {([['clicks', s.clicks], ['leads', s.leads], ['interested', s.interested], ['visits', s.visits], ['reservations', s.reservations], ['won', s.won]] as const).map(([key, value]) => (
                      <div key={key} className="min-w-0" data-testid={`partner-stat-${key}`}>
                        <dd className="text-[1rem] font-extrabold tabular-nums text-[var(--color-ink)]">{formatNumber(value, i18n.language)}</dd>
                        <dt className="truncate text-[0.75rem] text-[var(--color-ink-subtle)]" title={t(`partners.stat.${key}`)}>{t(`partners.stat.${key}`)}</dt>
                      </div>
                    ))}
                  </dl>
                }
                decision={
                  hasMoney ? (
                    <span className="flex w-full flex-col gap-1" data-testid="partner-money">
                      <span className="tabular-nums" dir="ltr">{t('partners.revenue')}: <strong>{money(s.revenue)}</strong></span>
                      <span className="tabular-nums" dir="ltr">
                        {partner.commission_type === 'fixed' ? (partner.commission_fixed !== null ? `${money(partner.commission_fixed)} × ${s.won} = ` : '') : partner.commission_percent !== null ? `${partner.commission_percent}% = ` : ''}
                        <strong data-testid="partner-commission-value">{s.commission === null || s.commission === undefined ? t('partners.noCommission') : money(s.commission)}</strong>
                      </span>
                      {partner.ledger && partner.ledger.due !== null && (
                        <span className="grid grid-cols-3 gap-1 text-center" data-testid="partner-ledger">
                          {([['due', partner.ledger.due], ['paid', partner.ledger.paid], ['balance', partner.ledger.balance]] as const).map(([key, value]) => (
                            <span key={key} data-testid={`partner-ledger-${key}`} className="min-w-0">
                              <span className="block truncate font-extrabold tabular-nums" dir="ltr">{money(value)}</span>
                              <span className="block truncate text-[0.75rem] text-[var(--color-ink-subtle)]">{t(`partners.statement.${key}`)}</span>
                            </span>
                          ))}
                        </span>
                      )}
                    </span>
                  ) : (
                    s.leads === 0 ? t('partners.noLeads') : `${t('partners.wonRate')}: ${rate === null ? '—' : `${rate}%`}`
                  )
                }
                foot={
                  <>
                    {canEdit && <Button size="sm" variant="secondary" icon={<Pencil className="size-3.5" />} onClick={() => setEditing(partner)} data-testid="edit-partner">{t('common.edit')}</Button>}
                    <Button size="sm" variant="outline" icon={<Link2 className="size-3.5" />} onClick={() => setLinkFor(partner)} data-testid="partner-new-link">{t('partners.newLink')}</Button>
                    {seesRevenue && canEdit && <Button size="sm" variant="outline" icon={<FileText className="size-3.5" />} onClick={() => setStatementFor(partner)} data-testid="partner-statement-open">{t('partners.statement.open')}</Button>}
                  </>
                }
                meta={`${s.last_lead_at ? t('partners.lastLead', { when: formatLastSeen(s.last_lead_at, i18n.language) }) : t('partners.noLeads')} · ${t('partners.links', { count: s.links })}`}
              />
            )
          })}
        </BoardGrid>
        {!allShown && partners.length > 2 && (
          <button type="button" onClick={() => setAllShown(true)} className="pressable min-h-11 w-full rounded-[var(--radius-control)] border border-[var(--color-line)] text-[0.875rem] font-semibold text-[var(--brand)] sm:hidden" data-testid="partners-more">
            {t('boards.more', { count: partners.length - 2 })}
          </button>
        )}
        </>
      )}

      <PartnerStatementDrawer partner={statementFor} onClose={() => setStatementFor(null)} />
      <PartnerDrawer open={editing !== null} partner={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />
      <LinkDrawer
        open={linkFor !== null}
        linkId={null}
        canEdit
        preset={linkFor ? { name: linkFor.name, partner_id: linkFor.id, channel: linkFor.type === 'influencer' ? 'influencer' : 'broker' } : undefined}
        onClose={() => setLinkFor(null)}
      />
    </>
  )
}
