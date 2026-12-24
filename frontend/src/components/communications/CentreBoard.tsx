import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { AlertTriangle, ArrowLeft, ArrowRight, Check, CircleSlash, FileCheck2, Inbox as InboxIcon, Mail, Megaphone, MessageCircle, Send, ShieldQuestion, UserRoundX } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Hint } from '@/components/boards/Hint'
import { spanOf } from '@/components/inbox/SlaClock'
import { fetchCentre, type CentreCard, type CentreCardKey, type CentreTone } from '@/features/communications'
import { SendRules } from '@/components/communications/SendRules'
import { cn } from '@/lib/cn'

const ICON: Record<CentreCardKey, LucideIcon> = {
  waiting: InboxIcon, unassigned: UserRoundX, approvals: FileCheck2, placing: ShieldQuestion, failed: CircleSlash,
  campaigns: Megaphone, reviews: AlertTriangle, whatsapp: MessageCircle, email: Mail,
}
const TONE: Record<CentreTone, string> = { ok: 'var(--color-success)', attention: 'var(--color-warning)', blocked: 'var(--color-danger)' }
const MARK: Record<CentreCard['channel'], string> = { all: 'var(--brand)', whatsapp: 'var(--color-status-won)', email: 'var(--color-status-new)' }

/**
 * The communications centre in one board. What needs a person is a card in the automation board's logic: a head with the
 * number, a drawn box of what happened, an arrow, a box of what is required in the state's colour, and the action at
 * the foot. What is fine collapses into a chip so a clear day is one short row, not nine cards saying nothing.
 *
 * Each number is the length of the list its link opens, read from one server answer; a card the person has no business
 * with is not sent at all.
 */
export function CentreBoard() {
  const { t } = useTranslation()
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['communications-centre'], queryFn: fetchCentre, staleTime: 30_000, refetchInterval: 60_000 })

  if (isError) {
    return <button type="button" onClick={() => void refetch()} className="t-small mb-3 text-[var(--color-ink-muted)] underline" data-testid="centre-retry">{t('channels.failed')}</button>
  }
  if (isLoading || !data) return <div className="mb-4 h-28 animate-pulse rounded-[var(--radius-card)] bg-[var(--color-chrome-fill)]" aria-hidden data-testid="centre-loading" />

  const ask = data.cards.filter((card) => card.tone !== 'ok')
  const fine = data.cards.filter((card) => card.tone === 'ok')

  return (
    <section className="mb-4 space-y-2" data-testid="centre-board" data-attention={data.attention}>
      {ask.length > 0 && (
        <div className="flex flex-wrap gap-2" data-testid="centre-ask">
          {ask.map((card) => <AskCard key={card.key} card={card} />)}
        </div>
      )}
      {fine.length > 0 && (
        <ul className="flex flex-wrap gap-1.5" data-testid="centre-fine" aria-label={t('centre.fine')}>
          {fine.map((card) => <FineChip key={card.key} card={card} />)}
        </ul>
      )}
      <SendRules />
    </section>
  )
}

function useHappened() {
  const { t } = useTranslation()

  return (card: CentreCard) => {
    const span = card.happened.minutes != null ? spanOf(card.happened.minutes) : null

    return t(`centre.happened.${card.happened.code}`, {
      n: card.happened.n ?? 0,
      span: span ? `${span.n} ${t(`inbox.sla.unit_${span.unit}`)}` : '—',
    })
  }
}

function AskCard({ card }: { card: CentreCard }) {
  const { t, i18n } = useTranslation()
  const happened = useHappened()
  const Icon = ICON[card.key]
  const Arrow = i18n.dir() === 'rtl' ? ArrowLeft : ArrowRight
  const tone = TONE[card.tone]
  const tint = `color-mix(in srgb, ${tone} 12%, transparent)`

  return (
    <article
      className="flex min-w-0 flex-[1_1_16rem] flex-col gap-2 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-3"
      data-testid={`centre-card-${card.key}`}
      data-tone={card.tone}
    >
      <header className="flex min-w-0 items-center gap-2">
        <span className="grid size-8 shrink-0 place-items-center rounded-full" style={{ background: `color-mix(in srgb, ${MARK[card.channel]} 16%, transparent)`, color: MARK[card.channel] }} aria-hidden>
          <Icon className="size-4" />
        </span>
        <span className="min-w-0 flex-1 truncate font-semibold" title={t(`centre.card.${card.key}`)}>{t(`centre.card.${card.key}`)}</span>
        {card.key === 'email' && (
          <Hint text={t('channels.cap.replies')} />
        )}
        <span className="tabular text-[1.375rem] font-extrabold leading-none" style={{ color: tone }} data-testid={`centre-count-${card.key}`}>{card.count ?? '—'}</span>
      </header>
      <div className="grid grid-cols-[1fr_auto_1fr] items-stretch gap-1.5">
        <div className="rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] p-2 text-[0.8125rem] leading-snug text-[var(--color-ink-muted)]" data-testid={`centre-happened-${card.key}`}>
          {happened(card)}
        </div>
        <Arrow className="size-4 self-center text-[var(--color-ink-subtle)]" aria-hidden />
        <div className="flex items-start gap-1 rounded-[var(--radius-control)] p-2 text-[0.8125rem] font-medium leading-snug" style={{ background: tint }} data-testid={`centre-required-${card.key}`}>
          <Send className="mt-0.5 size-3.5 shrink-0 scale-x-[-1]" style={{ color: tone }} aria-hidden />
          <span className="min-w-0">{card.required ? t(`centre.required.${card.required.code}`) : '—'}</span>
        </div>
      </div>
      <div className="mt-auto flex items-center gap-2 pt-0.5 text-[0.8125rem] font-semibold">
        <Link to={card.to} className="pressable inline-flex h-8 items-center rounded-full px-3" style={{ background: tone, color: '#fff' }} data-testid={`centre-open-${card.key}`}>
          {t(`centre.open.${card.key}`)}
        </Link>
        {card.required && <span className="ms-auto truncate text-[var(--color-ink-subtle)]">{t(`centre.actor.${card.required.actor}`)}</span>}
      </div>
    </article>
  )
}

function FineChip({ card }: { card: CentreCard }) {
  const { t } = useTranslation()
  const Icon = ICON[card.key]

  return (
    <li className="flex min-w-0 flex-[1_1_9.5rem]" data-testid={`centre-fine-${card.key}`}>
      <Link to={card.to} className="pressable inline-flex min-w-0 flex-1 items-center gap-1.5 rounded-full bg-[color-mix(in_srgb,var(--color-success)_10%,transparent)] px-3 py-1.5 text-[0.8125rem] font-medium text-[var(--color-ink-2)]" title={t(`centre.card.${card.key}`)}>
        <Check className="size-3.5 shrink-0 text-[var(--color-success)]" aria-hidden />
        <Icon className="size-3.5 shrink-0 text-[var(--color-ink-subtle)]" aria-hidden />
        <span className="min-w-0 flex-1 truncate">{t(`centre.card.${card.key}`)}</span>
        <span className={cn('tabular shrink-0 text-[var(--color-ink-subtle)]')}>{card.count ?? '✓'}</span>
      </Link>
    </li>
  )
}
