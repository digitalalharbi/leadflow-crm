import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  ArrowLeft, ArrowRight, CirclePause, Copy, Ellipsis, Film, Image as ImageIcon, LayoutGrid, MessageSquareQuote, Replace, Shuffle, Sparkles, Type, Waves,
} from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody, Drawer, EmptyState, PageHeader, Skeleton, Textarea } from '@/components/ui'
import { ExportButton } from '@/components/campaigns/ad/ExportButton'
import { OptionChips } from '@/components/boards/FilterChips'
import { RankedRingBoard } from '@/components/boards/RankedRingBoard'
import { PlatformChips } from '@/components/ui/PlatformChips'
import { RingProgress, StatusPill, type StatusKey } from '@/components/visual'
import { platformColor } from '@/components/charts'
import { ApiError } from '@/lib/api'
import { generateDrafts, setDraftStatus, useCreatives, useDrafts, writeDraft, type CreativeRow } from '@/features/creatives'
import { propose } from '@/features/proposals'
import { useAdRecommendations, type AdRecommendation } from '@/features/campaignAdvice'
import type { DraftView } from '@/features/agentChat'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatMoneyCompact, formatNumber } from '@/lib/format'
import { Gate } from '@/components/access/Gate'
import { cn } from '@/lib/cn'

const FORMAT_ICON: Record<string, LucideIcon> = { video: Film, image: ImageIcon, carousel: LayoutGrid }
const STATUS: Record<CreativeRow['status'], StatusKey | null> = { active: 'active', paused: 'paused', ended: 'completed', unknown: null }

type Ask = { ad: CreativeRow; kind: 'pause' | 'duplicate' | 'replace' } | null

/**
 * Creative operations: every ad as what it is — a preview — and what it
 * brought: qualified leads, won deals, revenue, and how tired it is.
 *
 * New copy, hooks and variations are drafts (from the Creative Agent when the
 * AI is on, from a person when it is not). Pausing, duplicating and replacing a
 * live ad are proposals, decided in the approval inbox like every change.
 */
const CREATIVE_PLATFORMS = ['meta', 'tiktok', 'google_ads', 'snapchat', 'x', 'linkedin']

export function CreativesPage() {
  const { t, i18n } = useTranslation()
  const [days, setDays] = useState(30)
  const [platform, setPlatform] = useState('')
  const [draftsFor, setDraftsFor] = useState<CreativeRow | null>(null)
  const [ask, setAsk] = useState<Ask>(null)
  const { data, isLoading } = useCreatives(days, platform)
  const { data: recos } = useAdRecommendations(days)
  const Back = i18n.dir() === 'rtl' ? ArrowRight : ArrowLeft

  return (
    <>
      <PageHeader
        title={t('creatives.title')}
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <OptionChips label={t('common.date')} value={String(days)} onChange={(k) => setDays(Number(k))} testId="creatives-range"
              options={[7, 30, 90].map((d) => ({ key: String(d), label: t('dashboard.lastDays', { count: d }) }))} />
            <PlatformChips label={t('leads.platform')} value={platform} onChange={setPlatform} allLabel={t('campaigns.allPlatforms')} testId="creatives-platform"
              platforms={CREATIVE_PLATFORMS} names={Object.fromEntries(CREATIVE_PLATFORMS.map((p) => [p, t(`platforms.${p}`)]))} />
            <ExportButton path="/creatives/export" params={{ days, platform: platform || undefined }} filename="ads.csv" testId="creatives-export" />
          </div>
        }
      />
      <Link to="/campaigns" className="mb-3 inline-flex items-center gap-1.5 text-[0.9375rem] text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]">
        <Back className="size-4" aria-hidden />
        {t('campaigns.title')}
      </Link>

      {isLoading || !data ? (
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">{Array.from({ length: 6 }).map((_, i) => <Skeleton key={i} className="h-80" />)}</div>
      ) : data.creatives.length === 0 ? (
        <Card><CardBody><EmptyState icon={<Sparkles className="size-6" />} title={t('creatives.emptyTitle')} body={t('creatives.emptyBody')} /></CardBody></Card>
      ) : (
        <div className="space-y-3">
        <Card data-testid="creative-board">
          <CardBody>
            {/* One board: a ring and the ranked ads. Qualified first: volume flatters the cheapest creative. */}
            <RankedRingBoard
              testId="creative-ranking"
              initialMetric="qualified"
              rows={data.creatives.map((c) => ({
                key: c.id,
                label: c.name,
                color: platformColor(c.platform ?? ''),
                values: { qualified: c.qualified, leads: c.leads, won: c.won, ctr: c.ctr, fatigue: c.fatigue, spend: c.spend },
              }))}
              metrics={[
                { key: 'qualified', label: t('campaigns.stage.qualified'), format: (v) => formatNumber(v, i18n.language) },
                { key: 'leads', label: t('campaigns.leads'), format: (v) => formatNumber(v, i18n.language) },
                { key: 'won', label: t('campaigns.stage.won'), format: (v) => formatNumber(v, i18n.language) },
                { key: 'ctr', label: 'CTR', format: (v) => `${v}%`, additive: false },
                { key: 'fatigue', label: t('creatives.fatigue'), format: (v) => `${v}%`, additive: false },
                ...(data.creatives.some((c) => c.spend !== null) ? [{ key: 'spend', label: t('campaigns.spend'), format: (v: number) => formatMoneyCompact(v, data.currency, i18n.language) }] : []),
              ]}
            />
          </CardBody>
        </Card>
        <VerdictStrip rows={data.creatives} />
        <div className="grid grid-cols-[repeat(auto-fit,minmax(13rem,1fr))] gap-2.5" data-testid="creative-grid">
          {data.creatives.map((c) => (
            <CreativeCard key={c.id} row={c} days={days} currency={data.currency} recos={(recos ?? []).filter((r) => r.ad.id === c.id)} onDrafts={() => setDraftsFor(c)} onAsk={(kind) => setAsk({ ad: c, kind })} />
          ))}
        </div>
        </div>
      )}

      {draftsFor && <DraftsDrawer ad={draftsFor} onClose={() => setDraftsFor(null)} />}
      {ask && <ProposeModal ask={ask} candidates={data?.creatives ?? []} onClose={() => setAsk(null)} />}
    </>
  )
}

function CreativeCard({ row, days, currency, recos, onDrafts, onAsk }: { row: CreativeRow; days: number; currency: string; recos: AdRecommendation[]; onDrafts: () => void; onAsk: (kind: 'pause' | 'duplicate' | 'replace') => void }) {
  const { t, i18n } = useTranslation()
  const Format = FORMAT_ICON[row.creative?.format ?? ''] ?? Type
  const status = STATUS[row.status]
  const tired = row.fatigue !== null && row.fatigue >= 30
  const top = row.lost_reasons?.[0]
  const topLoss = top
    ? t('creatives.lostTop', { reason: top.label ?? (top.key === 'unspecified' ? t('creatives.lostUnspecified') : top.key), count: formatNumber(top.count, i18n.language) })
    : ''
  const [more, setMore] = useState(false)
  // The list behind the revenue: this ad's won leads over the same window the figure was counted in.
  const wonList = `/leads?${new URLSearchParams({ ad_ref: row.id, status: 'won', date_from: new Date(Date.now() - (days - 1) * 86_400_000).toISOString().slice(0, 10), date_to: new Date().toISOString().slice(0, 10) })}`
  const unpriced = row.won_unpriced ?? 0

  return (
    <article className="overflow-hidden rounded-[var(--radius-card)] bg-[var(--color-surface)] shadow-[var(--shadow-card)]" data-testid="creative-card" data-tone={row.fatigue === null ? 'none' : tired ? 'warn' : 'good'}>
      <div className="relative grid h-24 place-items-center bg-[var(--color-chrome-fill)]">
        {row.creative?.thumbnail_url ? (
          <img src={row.creative.thumbnail_url} alt="" className="size-full object-cover" loading="lazy" referrerPolicy="no-referrer" />
        ) : (
          <Format className="size-9 text-[var(--color-ink-subtle)]" aria-hidden />
        )}
        <span className="absolute start-2 top-2 size-3 rounded-full ring-2 ring-[var(--color-surface)]" style={{ background: platformColor(row.platform ?? '') }} title={t(`platforms.${row.platform ?? 'other'}`)} />
        {status && <span className="absolute end-2 top-2"><StatusPill status={status} iconOnly /></span>}
        {row.fatigue !== null && (
          <span className="absolute bottom-2 end-2 rounded-full bg-[var(--color-surface)] p-0.5 shadow-[var(--shadow-card)]" title={t('creatives.fatigue')} data-testid="creative-fatigue">
            <RingProgress size={38} thickness={4} value={row.fatigue} tone={tired ? (row.fatigue >= 50 ? 'bad' : 'warn') : 'good'}>
              <Waves className="size-3.5" aria-hidden />
            </RingProgress>
          </span>
        )}
      </div>

      <div className="space-y-2 p-2.5">
        <div className="min-w-0">
          {row.external_id && row.platform ? (
            <Link to={`/ads/${row.platform}/${encodeURIComponent(row.external_id)}`} className="block truncate text-[0.9375rem] font-semibold hover:text-[var(--brand)]" dir="auto" title={row.name} data-testid="creative-open">{row.name}</Link>
          ) : (
            <p className="truncate text-[0.9375rem] font-semibold" dir="auto" title={row.name}>{row.name}</p>
          )}
          <p className="truncate text-[0.8125rem] text-[var(--color-ink-subtle)]" dir="auto" title={row.campaign?.name}>{row.campaign?.name ?? row.creative?.headline ?? '—'}</p>
        </div>

        <dl className="grid grid-cols-2 gap-1 text-center">
          {[
            ['ctr', row.ctr === null ? '—' : `${row.ctr}%`],
            ['qualified', formatNumber(row.qualified, i18n.language)],
          ].map(([k, v]) => (
            <div key={k} className="min-w-0">
              <dd className="truncate text-[0.9375rem] font-semibold tabular-nums" dir="ltr">{v}</dd>
              <dt className="truncate text-[0.8125rem] text-[var(--color-ink-subtle)]">{t(`creatives.metric.${k}`)}</dt>
            </div>
          ))}
        </dl>

        <Gate element="creatives.field.revenue">
          <dl className="grid grid-cols-2 gap-1 text-center" data-testid="creative-money">
            <div className="min-w-0">
              <dd className="truncate text-[0.9375rem] font-semibold tabular-nums" dir="ltr" title={unpriced > 0 ? t('creatives.unpriced', { count: unpriced }) : undefined}>
                {row.revenue === null || row.revenue === undefined ? '—' : <Link to={wonList} className="hover:underline" data-testid="creative-revenue-link">{formatMoneyCompact(row.revenue, currency, i18n.language)}</Link>}
                {unpriced > 0 && <span aria-hidden className="ms-0.5 text-[var(--color-warning)]">*</span>}
              </dd>
              <dt className="truncate text-[0.8125rem] text-[var(--color-ink-subtle)]">{t('creatives.metric.revenue')}</dt>
            </div>
            <div className="min-w-0">
              <dd className={cn('truncate text-[0.9375rem] font-semibold tabular-nums', row.profit != null && row.profit < 0 && 'text-[var(--color-danger)]')} dir="ltr" data-testid="creative-profit">{formatMoneyCompact(row.profit, currency, i18n.language)}</dd>
              <dt className="truncate text-[0.8125rem] text-[var(--color-ink-subtle)]" title={t('creatives.profitHint')}>{t('creatives.metric.profit')}</dt>
            </div>
          </dl>
        </Gate>
        {recos.map((r) => (
          <Link key={r.reason} to={r.href} className="flex min-w-0 items-center justify-center gap-1.5 rounded-full bg-[var(--brand-soft)] px-2 py-0.5 text-[0.8125rem]" data-testid="creative-reco" data-reason={r.reason} data-confidence={r.confidence}
            title={[t(`creatives.reco.${r.reason}`), ...r.evidence.map((e) => `${t(`creatives.recoEvidence.${e.key}`, { defaultValue: e.key })}: ${e.value}`), `${t('creatives.recoConfidence')}: ${t(`creatives.recoLevel.${r.confidence}`)}`].join(' · ')}>
            <span className="truncate">{t(`creatives.reco.${r.reason}`)}</span>
            <span className="shrink-0 text-[var(--color-ink-subtle)]">{t(`creatives.recoLevel.${r.confidence}`)}</span>
          </Link>
        ))}

        {topLoss && (
          <p className="truncate text-center text-[0.8125rem] text-[var(--color-ink-subtle)]" data-testid="creative-lost-top" title={topLoss}>{topLoss}</p>
        )}

        <div className="border-t border-[var(--color-line)] pt-1.5" data-testid="creative-actions">
          <div className="flex items-center gap-1">
            <ActionIcon icon={MessageSquareQuote} label={t('creatives.kind.copy')} onClick={onDrafts} testId="act-copy" badge={row.drafts} />
            <button type="button" onClick={() => setMore((v) => !v)} aria-expanded={more} aria-label={t('creatives.more')} title={t('creatives.more')} data-testid="creative-more"
              className="ms-auto grid size-8 place-items-center rounded-full text-[var(--color-ink-muted)] hover:bg-[var(--brand-soft)] hover:text-[var(--brand)]">
              <Ellipsis className="size-4" aria-hidden />
            </button>
          </div>
          {more && (
            <div className="mt-1 flex flex-wrap items-center gap-1" data-testid="creative-more-actions">
              <ActionIcon icon={Sparkles} label={t('creatives.kind.hook')} onClick={onDrafts} testId="act-hook" />
              <ActionIcon icon={Shuffle} label={t('creatives.kind.variation')} onClick={onDrafts} testId="act-variation" />
              <ActionIcon icon={Copy} label={t('creatives.duplicate')} onClick={() => onAsk('duplicate')} disabled={!row.on_platform || !row.ad_set} testId="act-duplicate" />
              <ActionIcon icon={CirclePause} label={t('proposals.action.pause')} onClick={() => onAsk('pause')} disabled={!row.on_platform || row.status !== 'active'} testId="act-pause" />
              <ActionIcon icon={Replace} label={t('creatives.replace')} onClick={() => onAsk('replace')} disabled={!row.on_platform} testId="act-replace" />
            </div>
          )}
        </div>
      </div>
    </article>
  )
}

/** What every card used to say in its own box, said once above the list: how many to replace, how many to keep, how many have no signal. */
function VerdictStrip({ rows }: { rows: CreativeRow[] }) {
  const { t, i18n } = useTranslation()
  const known = rows.filter((r) => r.fatigue !== null)
  const tired = known.filter((r) => (r.fatigue ?? 0) >= 30).length
  const fmt = (n: number) => formatNumber(n, i18n.language)

  return (
    <div className="mb-2.5 flex flex-wrap items-center gap-x-4 gap-y-1 rounded-xl bg-[var(--color-chrome-fill)] px-3 py-2 text-[0.875rem]" data-testid="creatives-verdict-strip">
      <Waves className="size-4 text-[var(--color-ink-muted)]" aria-hidden />
      <span data-testid="verdict-replace" className="font-semibold text-[var(--color-warning)]">{t('creatives.verdict.replace')} {fmt(tired)}</span>
      <ArrowRight className="size-4 text-[var(--color-ink-subtle)] rtl:rotate-180" aria-hidden />
      <span data-testid="verdict-keep">{t('creatives.verdict.keep')} {fmt(known.length - tired)}</span>
      <span data-testid="verdict-none" className="text-[var(--color-ink-muted)]">{t('creatives.verdict.noSignal')} {fmt(rows.length - known.length)}</span>
    </div>
  )
}

function ActionIcon({ icon: Icon, label, onClick, disabled, testId, badge }: { icon: LucideIcon; label: string; onClick: () => void; disabled?: boolean; testId: string; badge?: number }) {
  return (
    <button
      type="button"
      onClick={onClick}
      disabled={disabled}
      title={label}
      aria-label={label}
      data-testid={testId}
      className={cn('relative grid size-8 place-items-center rounded-full text-[var(--color-ink-muted)] hover:bg-[var(--brand-soft)] hover:text-[var(--brand)] disabled:opacity-35 disabled:hover:bg-transparent')}
    >
      <Icon className="size-4" aria-hidden />
      {badge ? <span className="absolute -end-0.5 -top-0.5 grid size-4 place-items-center rounded-full bg-[var(--brand)] text-[0.8125rem] font-bold text-[var(--brand-contrast)]">{badge}</span> : null}
    </button>
  )
}

function DraftsDrawer({ ad, onClose }: { ad: CreativeRow; onClose: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const { data: drafts = [] } = useDrafts(ad.id)
  const [kind, setKind] = useState<DraftView['kind']>('copy')
  const [manual, setManual] = useState<string | null>(null)

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['creative-drafts', ad.id] })
    void queryClient.invalidateQueries({ queryKey: ['creatives'] })
  }

  const ai = useMutation({
    mutationFn: () => generateDrafts(ad.id, kind),
    onSuccess: refresh,
    onError: (caught) => {
      // The AI is off: say so, and let a person write the draft instead.
      // 409 is the stated "AI is off" answer; anything else is a real error.
      if (caught instanceof ApiError && caught.status === 409) {
        setManual('')
        toast(t('creatives.aiOff'), 'info')
        return
      }
      toast(translateError(caught), 'error')
    },
  })

  const write = useMutation({
    mutationFn: () => writeDraft(ad.id, kind, (manual ?? '').split('\n').map((s) => s.trim()).filter(Boolean)),
    onSuccess: () => {
      setManual(null)
      refresh()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const mark = useMutation({ mutationFn: ({ id, status }: { id: string; status: 'used' | 'dismissed' }) => setDraftStatus(id, status), onSuccess: refresh })

  return (
    <Drawer open onClose={onClose} title={ad.name} description={t('creatives.draftsHint')} testId="drafts-drawer">
      <div className="space-y-4">
        <div className="flex gap-1" role="radiogroup">
          {(['copy', 'hook', 'variation'] as const).map((k) => (
            <button key={k} type="button" role="radio" aria-checked={kind === k} onClick={() => setKind(k)} className={cn('flex-1 rounded-full px-3 py-1.5 text-[0.9375rem]', kind === k ? 'bg-[var(--brand)] text-[var(--brand-contrast)]' : 'bg-[var(--color-chrome-fill)]')}>
              {t(`creatives.kind.${k}`)}
            </button>
          ))}
        </div>
        <div className="flex gap-2">
          <Button icon={<Sparkles className="size-4" />} loading={ai.isPending} onClick={() => ai.mutate()} data-testid="drafts-ai">{t('creatives.askAgent')}</Button>
          <Button variant="outline" onClick={() => setManual('')} data-testid="drafts-manual">{t('creatives.writeMyself')}</Button>
        </div>

        {manual !== null && (
          <div className="space-y-2">
            <Textarea label={t('creatives.oneLinePerOption')} value={manual} onChange={(e) => setManual(e.target.value)} data-testid="drafts-text" />
            <Button size="sm" loading={write.isPending} disabled={manual.trim() === ''} onClick={() => write.mutate()} data-testid="drafts-save">{t('common.save')}</Button>
          </div>
        )}

        <ul className="space-y-2" data-testid="drafts-list">
          {drafts.map((d) => (
            <li key={d.id} className={cn('rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] p-3', d.status !== 'draft' && 'opacity-60')}>
              <p className="mb-1 text-[0.8125rem] text-[var(--color-ink-subtle)]">{t(`creatives.kind.${d.kind}`)} · {t(`creatives.source.${d.source ?? 'user'}`, { defaultValue: '' })}</p>
              <ol className="list-decimal space-y-1 ps-5 text-[0.9375rem]" dir="auto">{d.items.map((line, i) => <li key={i}>{line}</li>)}</ol>
              {d.flags.length > 0 && <p className="mt-1 text-[0.8125rem] text-[var(--color-danger)]">{t('creatives.flagged', { words: d.flags.join('، ') })}</p>}
              {d.status === 'draft' && (
                <div className="mt-2 flex gap-1.5">
                  <Button size="sm" variant="ghost" onClick={() => mark.mutate({ id: d.id, status: 'used' })}>{t('creatives.markUsed')}</Button>
                  <Button size="sm" variant="ghost" onClick={() => mark.mutate({ id: d.id, status: 'dismissed' })}>{t('creatives.dismiss')}</Button>
                </div>
              )}
            </li>
          ))}
        </ul>
      </div>
    </Drawer>
  )
}

function ProposeModal({ ask, candidates, onClose }: { ask: NonNullable<Ask>; candidates: CreativeRow[]; onClose: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [reason, setReason] = useState('')
  const [replacement, setReplacement] = useState('')
  const { ad, kind } = ask

  const others = candidates.filter((c) => c.id !== ad.id && c.platform === ad.platform && c.creative?.external_id)

  const send = useMutation({
    mutationFn: () => {
      if (kind === 'pause') return propose({ action: 'pause', ad_id: ad.id, reason })
      if (kind === 'duplicate') return propose({ action: 'create_ad', ad_set_id: ad.ad_set?.id, payload: { name: `${ad.name} (2)`, creative_id: ad.creative?.external_id }, reason })
      return propose({ action: 'update_creative', ad_id: ad.id, payload: { creative_id: replacement }, reason })
    },
    onSuccess: ({ proposal }) => {
      void queryClient.invalidateQueries({ queryKey: ['proposals'] })
      toast(proposal.status === 'blocked' ? t('proposals.filedBlocked') : t('proposals.filed'), proposal.status === 'blocked' ? 'error' : 'success')
      onClose()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <Drawer
      open
      onClose={onClose}
      title={t(`creatives.ask.${kind}`)}
      description={t('proposals.needsApproval')}
      size="sm"
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>{t('common.cancel')}</Button>
          <Button loading={send.isPending} disabled={reason.trim() === '' || (kind === 'replace' && !replacement)} onClick={() => send.mutate()} data-testid="creative-propose">{t('proposals.submit')}</Button>
        </>
      }
    >
      <div className="space-y-4">
        <p className="text-[0.9375rem] font-semibold" dir="auto">{ad.name}</p>
        {kind === 'replace' && (
          <div className="space-y-1">
            <span className="t-caption">{t('creatives.replaceWith')}</span>
            <OptionChips
              label={t('creatives.replaceWith')}
              testId="creative-replacement"
              value={replacement}
              onChange={(next) => setReplacement(next === replacement ? '' : next)}
              options={others.map((c) => ({ key: c.creative!.external_id!, label: c.name }))}
            />
          </div>
        )}
        <Textarea label={t('proposals.reason')} value={reason} onChange={(e) => setReason(e.target.value)} data-testid="creative-reason" />
      </div>
    </Drawer>
  )
}
