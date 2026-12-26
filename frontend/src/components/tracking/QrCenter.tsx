import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { CalendarCheck, Download, KeyRound, QrCode, Printer, ScanLine, Sparkles, TrendingUp, Users } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, CompactList, CompactRow, EmptyState, MetricPill, Modal, Skeleton } from '@/components/ui'
import { KpiCard } from '@/components/visual'
import { downloadLinkQr, fetchLinkQr, PLACEMENTS, PRINT_SIZES, printableQr, type Placement, type PrintSize, type TrackingLink } from '@/features/tracking'
import { formatMoneyCompact, formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'
import { can, useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'

/**
 * Every printed code in one place: filter by what it is printed on, see what each one has
 * brought — scans, leads, interested, visits, reservations, revenue — and take it away as an SVG,
 * a PNG, or a page ready for the printer.
 */
export function QrCenter({ links, onOpen }: { links: TrackingLink[]; onOpen: (id: string) => void }) {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const [placement, setPlacement] = useState<Placement | 'all'>('all')
  const [printing, setPrinting] = useState<TrackingLink | null>(null)

  const codes = links.filter((l) => l.kind === 'qr')
  const shown = placement === 'all' ? codes : codes.filter((l) => (l.placement ?? 'other') === placement)
  const count = (p: Placement) => codes.filter((l) => (l.placement ?? 'other') === p).length
  const sum = (key: 'clicks' | 'leads' | 'interested' | 'visits_done' | 'reservations' | 'revenue') => shown.reduce((n, l) => n + (l.stats[key] ?? 0), 0)

  if (codes.length === 0) return <EmptyState title={t('qrCenter.emptyTitle')} body={t('qrCenter.emptyBody')} />

  const kpis: [string, LucideIcon, number][] = [
    ['scans', ScanLine, sum('clicks')], ['leads', Users, sum('leads')], ['interested', Sparkles, sum('interested')],
    ['visits', CalendarCheck, sum('visits_done')], ['reservations', KeyRound, sum('reservations')],
  ]

  return (
    <div className="space-y-3" data-testid="qr-center">
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6" data-testid="qr-kpis">
        {kpis.map(([key, Icon, value]) => (
          <KpiCard key={key} testId={`qk-${key}`} valueTestId={`qk-${key}-value`} label={t(`qrCenter.stat.${key}`)} icon={Icon} value={formatNumber(value, i18n.language)} />
        ))}
        {can.has(user, 'revenue.view') && <KpiCard testId="qk-revenue" valueTestId="qk-revenue-value" label={t('qrCenter.stat.revenue')} icon={TrendingUp} tone="good" value={formatMoneyCompact(sum('revenue'), 'SAR', i18n.language)} />}
      </div>

      <div className="flex flex-wrap gap-1.5" role="group" aria-label={t('qrCenter.printedOn')} data-testid="qr-placements">
        {(['all', ...PLACEMENTS] as const).map((p) => (
          <button
            key={p}
            type="button"
            aria-pressed={placement === p}
            data-testid={`qr-placement-${p}`}
            onClick={() => setPlacement(p)}
            className={cn('pressable rounded-full px-3 py-1 text-[0.9375rem] font-semibold', placement === p ? 'bg-[var(--brand)] text-[var(--brand-contrast)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}
          >
            {p === 'all' ? t('qrCenter.all') : t(`tracking.placements.${p}`)}
            <span className="ms-1.5 tabular-nums opacity-75">{p === 'all' ? codes.length : count(p)}</span>
          </button>
        ))}
      </div>

      {shown.length === 0 ? (
        <EmptyState title={t('qrCenter.noneHere')} />
      ) : (
        <CompactList testId="qr-list">
          {shown.map((link) => <QrCard key={link.id} link={link} onOpen={() => onOpen(link.id)} onPrint={() => setPrinting(link)} />)}
        </CompactList>
      )}

      <PrintDialog link={printing} onClose={() => setPrinting(null)} />
    </div>
  )
}

function QrCard({ link, onOpen, onPrint }: { link: TrackingLink; onOpen: () => void; onPrint: () => void }) {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const toast = useUi((s) => s.toast)
  const { data: svg } = useQuery({ queryKey: ['tracking-qr', link.id], queryFn: () => fetchLinkQr(link.id), staleTime: 5 * 60_000 })
  const s = link.stats
  const cells: [string, number | undefined][] = [['scans', s.clicks], ['leads', s.leads], ['interested', s.interested], ['visits', s.visits_done], ['reservations', s.reservations]]
  const save = (format: 'svg' | 'png') => downloadLinkQr(link.id, format, link.name).catch(() => toast(t('errors.network'), 'error'))
  const btn = 'pressable grid size-8 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]'

  return (
    <CompactRow
      testId={`qr-${link.token}`}
      title={link.name}
      subtitle={[link.placement ? t(`tracking.placements.${link.placement}`) : null, link.project?.name, link.rep?.name, link.partner?.name].filter(Boolean).join(' · ') || `/t/${link.token}`}
      onOpen={onOpen}
      figure={formatNumber(s.leads ?? 0, i18n.language)}
      action={(
        <span className="flex shrink-0 items-center gap-1">
          <button type="button" className={cn(btn, 'max-sm:hidden')} onClick={() => void save('svg')} title="SVG" aria-label="SVG" data-testid={`qr-svg-${link.token}`}><Download className="size-4" aria-hidden /></button>
          <button type="button" className={cn(btn, 'max-sm:hidden')} onClick={() => void save('png')} title="PNG" aria-label="PNG" data-testid={`qr-png-${link.token}`}><Download className="size-4" aria-hidden /></button>
          <button type="button" className={btn} onClick={onPrint} title={t('qrCenter.print')} aria-label={t('qrCenter.print')} data-testid={`qr-print-${link.token}`}><Printer className="size-4" aria-hidden /></button>
        </span>
      )}
    >
      <span className="size-10 shrink-0 overflow-hidden rounded-lg bg-white p-0.5" data-testid={`qr-thumb-${link.token}`}>
        {svg ? <img src={`data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`} alt={t('tracking.qr.alt', { name: link.name })} className="size-full" /> : <Skeleton className="size-full" />}
      </span>
      <span className="flex min-w-0 shrink items-center gap-1 max-md:hidden">
        {cells.map(([key, value]) => <MetricPill key={key} testId={`qr-${link.token}-${key}`} label={t(`qrCenter.stat.${key}`)} value={formatNumber(value ?? 0, i18n.language)} />)}
        {can.has(user, 'revenue.view') && <MetricPill testId={`qr-revenue-${link.token}`} label={t('qrCenter.stat.revenue')} value={formatMoneyCompact(s.revenue, 'SAR', i18n.language)} />}
      </span>
    </CompactRow>
  )
}

/** Pick the size it will be printed at, see it, send it to the printer. */
function PrintDialog({ link, onClose }: { link: TrackingLink | null; onClose: () => void }) {
  const { t, i18n } = useTranslation()
  const [size, setSize] = useState<PrintSize>('flyer')
  const { data: svg } = useQuery({ queryKey: ['tracking-qr', link?.id], queryFn: () => fetchLinkQr(link!.id), enabled: link !== null })

  const html = link && svg
    ? printableQr(svg, {
      title: link.name, url: link.url, size, dir: i18n.language.startsWith('ar') ? 'rtl' : 'ltr',
      subtitle: [link.placement ? t(`tracking.placements.${link.placement}`) : null, link.project?.name].filter(Boolean).join(' · '),
    })
    : null

  const print = () => {
    if (!html) return
    const w = window.open('', '_blank', 'width=720,height=900')
    if (!w) return
    w.document.write(html)
    w.document.close()
    w.focus()
    w.print()
  }

  return (
    <Modal
      open={link !== null}
      onClose={onClose}
      title={link ? `${t('qrCenter.printReady')} — ${link.name}` : ''}
      size="md"
      footer={<Button icon={<Printer className="size-4" />} onClick={print} disabled={!html} data-testid="qr-print-go">{t('qrCenter.print')}</Button>}
    >
      <div className="space-y-3" data-testid="qr-print-dialog">
        <div className="flex gap-2" role="group" aria-label={t('qrCenter.size')}>
          {PRINT_SIZES.map((s) => (
            <button key={s} type="button" aria-pressed={size === s} data-testid={`qr-size-${s}`} onClick={() => setSize(s)}
              className={cn('pressable flex-1 rounded-xl border p-2 text-start', size === s ? 'border-[var(--brand)] bg-[var(--brand-soft)]' : 'border-[var(--color-border)]')}>
              <span className="t-small block font-semibold">{t(`qrCenter.sizes.${s}`)}</span>
              <span className="t-caption block">{t(`qrCenter.sizeHint.${s}`)}</span>
            </button>
          ))}
        </div>
        <div className="grid place-items-center rounded-xl bg-[var(--color-surface-muted)] p-3">
          {svg ? <img src={`data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`} alt="" className="size-48 rounded-lg bg-white p-2" /> : <QrCode className="size-16 text-[var(--color-ink-subtle)]" aria-hidden />}
        </div>
      </div>
    </Modal>
  )
}
