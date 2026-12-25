import type { ReactNode } from 'react'
import { AlertTriangle, CheckCircle2, Clock, Inbox, Link2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Hint } from '@/components/boards/Hint'
import type { CommandSummary } from '@/features/integrationCommand'
import { formatLastSeen, formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

export type HeaderTarget = 'ready' | 'connected' | 'last' | 'received' | 'attention'

/**
 * The page's answer in five indicators: is it ready, how many channels are connected, when something last got in, how many leads arrived
 * and what needs a person. "Connected" and "receiving" are different facts, so the first indicator measures the second. Each indicator is a
 * button that opens exactly the rows that make its number.
 */
export function CommandHeader({ summary, days, onOpen, active }: { summary: CommandSummary; days: number; onOpen: (target: HeaderTarget) => void; active?: HeaderTarget | null }) {
  const { t, i18n } = useTranslation()
  const ready = summary.readiness
  const attentionTone = summary.attention > 0 ? 'bad' : 'good'

  return (
    <section aria-label={t('icmd.title')} className="grid grid-cols-2 gap-2 sm:[grid-template-columns:repeat(auto-fit,minmax(11rem,1fr))] [&>*:last-child:nth-child(odd)]:col-span-2 sm:[&>*:last-child:nth-child(odd)]:col-span-1" data-testid="command-header">
      <Tile target="ready" active={active} onOpen={onOpen} label={t('icmd.header.ready')} tip={t('icmd.header.readyTip')} tone={ready === null ? 'neutral' : ready >= 80 ? 'good' : ready >= 40 ? 'warn' : 'bad'}
        figure={ready === null ? '—' : `${ready}%`} sub={t('icmd.header.receivingOf', { n: summary.receiving, m: summary.connected })}
        visual={<Ring value={ready} />} />
      <Tile target="connected" active={active} onOpen={onOpen} label={t('icmd.header.connected')} tip={t('icmd.header.connectedTip')} tone={summary.connected > 0 ? 'good' : 'neutral'}
        figure={`${formatNumber(summary.connected, i18n.language)}/${formatNumber(summary.total, i18n.language)}`} sub={t('icmd.header.channels')}
        visual={<Icon><Link2 className="size-5" aria-hidden /></Icon>} />
      <Tile target="last" active={active} onOpen={onOpen} label={t('icmd.header.last')} tip={t('icmd.header.lastTip')} tone={summary.lastSuccessAt ? 'good' : 'neutral'}
        figure={summary.lastSuccessAt ? formatLastSeen(summary.lastSuccessAt, i18n.language) : '—'} small
        visual={<Icon><Clock className="size-5" aria-hidden /></Icon>} />
      <Tile target="received" active={active} onOpen={onOpen} label={t('icmd.header.received', { n: days })} tip={t('icmd.header.receivedTip')} tone={summary.received ? 'good' : 'neutral'}
        figure={summary.received === null ? '—' : formatNumber(summary.received, i18n.language)}
        visual={<Icon><Inbox className="size-5" aria-hidden /></Icon>} />
      <Tile target="attention" active={active} onOpen={onOpen} label={t('icmd.header.attention')} tip={t('icmd.header.attentionTip')} tone={attentionTone}
        figure={summary.attention > 0 ? formatNumber(summary.attention, i18n.language) : <CheckCircle2 className="size-7" aria-label={t('ihub.allGood')} />}
        sub={summary.attention > 0 ? t('icmd.header.attentionSplit', { failed: summary.failed, unmapped: summary.unmapped }) : t('ihub.allGood')}
        visual={<Icon bad={summary.attention > 0}><AlertTriangle className="size-5" aria-hidden /></Icon>} />
    </section>
  )
}

const INK = { good: 'var(--color-success)', warn: 'var(--color-warning)', bad: 'var(--color-danger)', neutral: 'var(--color-ink-muted)' } as const

function Tile({ target, label, tip, figure, sub, tone, visual, small = false, onOpen, active }: {
  target: HeaderTarget; label: string; tip: string; figure: ReactNode; sub?: string; tone: keyof typeof INK; visual: ReactNode; small?: boolean
  onOpen: (target: HeaderTarget) => void; active?: HeaderTarget | null
}) {
  return (
    // The hint is a button too, so it lies over the tile's corner as its neighbour: a button inside a button is not valid.
    <div className="relative min-w-0">
      <button
        type="button"
        onClick={() => onOpen(target)}
        aria-pressed={active === target}
        data-testid={`header-${target}`}
        data-tone={tone}
        className={cn('pressable flex h-full w-full min-w-0 items-center gap-3 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 text-start shadow-[var(--shadow-card)] ring-1', active === target ? 'ring-[var(--brand)]' : 'ring-transparent')}
      >
        <span className="shrink-0" style={{ color: INK[tone] }}>{visual}</span>
        <span className="min-w-0 flex-1">
          <span className="block truncate pe-5 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]" title={label}>{label}</span>
          <span className={cn('block truncate font-extrabold tabular-nums leading-tight', small ? 'text-[1.0625rem]' : 'text-[1.5rem]')} style={{ color: INK[tone] }} dir="auto">{figure}</span>
          {sub && <span className="block truncate text-[0.8125rem] text-[var(--color-ink-subtle)]" title={sub}>{sub}</span>}
        </span>
      </button>
      <span className="absolute end-2 top-2"><Hint text={tip} /></span>
    </div>
  )
}

function Icon({ children, bad = false }: { children: ReactNode; bad?: boolean }) {
  return <span className="grid size-11 place-items-center rounded-full" style={{ background: `color-mix(in srgb, ${bad ? 'var(--color-danger)' : 'currentColor'} 12%, transparent)` }}>{children}</span>
}

/** The readiness ring: a drawn share, empty (not zero) when nothing is configured. */
function Ring({ value }: { value: number | null }) {
  const r = 18
  const c = 2 * Math.PI * r

  return (
    <svg viewBox="0 0 44 44" className="size-11 -rotate-90" role="img" aria-label={value === null ? '—' : `${value}%`}>
      <circle cx="22" cy="22" r={r} fill="none" stroke="var(--color-chrome-fill)" strokeWidth="5" />
      {value !== null && <circle cx="22" cy="22" r={r} fill="none" stroke="currentColor" strokeWidth="5" strokeLinecap="round" strokeDasharray={`${(value / 100) * c} ${c}`} />}
    </svg>
  )
}
