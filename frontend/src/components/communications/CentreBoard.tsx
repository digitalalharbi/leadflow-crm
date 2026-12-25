import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { AlertTriangle, Check, CircleSlash, FileCheck2, Inbox as InboxIcon, Mail, Megaphone, MessageCircle, Send, ShieldQuestion, UserRoundX } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { BoardCard } from '@/components/ui/BoardCard'
import { TONE_COLOR, type Tone } from '@/components/visual/tones'
import { spanOf } from '@/components/inbox/SlaClock'
import { fetchCentre, type CentreCard, type CentreCardKey, type CentreTone } from '@/features/communications'
import { SendRules } from '@/components/communications/SendRules'
import { cn } from '@/lib/cn'
import { FailureReason, FIX_LINK } from '@/components/messaging/FailureReason'

const ICON: Record<CentreCardKey, LucideIcon> = {
  waiting: InboxIcon, unassigned: UserRoundX, approvals: FileCheck2, placing: ShieldQuestion, failed: CircleSlash,
  campaigns: Megaphone, reviews: AlertTriangle, whatsapp: MessageCircle, email: Mail,
}
const TONE: Record<CentreTone, Tone> = { ok: 'good', attention: 'warn', blocked: 'bad' }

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

  const ask = (data.cards ?? []).filter((card) => card.tone !== 'ok')
  const fine = (data.cards ?? []).filter((card) => card.tone === 'ok')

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
  const { t } = useTranslation()
  const happened = useHappened()
  const tone = TONE[card.tone]

  return (
    <BoardCard
      testId={`centre-card-${card.key}`}
      title={t(`centre.card.${card.key}`)}
      icon={ICON[card.key]}
      tone={tone}
      figure={<span data-testid={`centre-count-${card.key}`}>{card.count ?? '—'}</span>}
      what={(
        <span className="flex min-w-0 flex-col gap-1.5">
          <span data-testid={`centre-happened-${card.key}`}>{happened(card)}</span>
          {(card.slices?.length ?? 0) > 0 && (
            <span className="flex flex-wrap gap-1" data-testid={`centre-slices-${card.key}`}>
              {card.slices?.map((s) => <FailureReason key={s.group} {...s} plain />)}
            </span>
          )}
        </span>
      )}
      decision={<span data-testid={`centre-required-${card.key}`}>{card.required ? t(`centre.required.${card.required.code}`) : '—'}</span>}
      decisionIcon={Send}
      foot={(
        <Link to={(card.slices?.[0] && FIX_LINK[card.slices[0].group]) || card.to} className="pressable inline-flex h-8 items-center rounded-full px-3 text-white" style={{ background: TONE_COLOR[tone] }} data-testid={`centre-open-${card.key}`}>
          {t(`centre.open.${card.key}`)}
        </Link>
      )}
      meta={card.required ? t(`centre.actor.${card.required.actor}`) : undefined}
      className="flex-[1_1_16rem]"
    />
  )
}

function FineChip({ card }: { card: CentreCard }) {
  const { t } = useTranslation()
  const Icon = ICON[card.key]

  return (
    <li className="flex min-w-0 flex-[1_1_9.5rem]" data-testid={`centre-fine-${card.key}`}>
      <Link to={card.to} className="pressable inline-flex min-w-0 flex-1 items-center gap-1.5 rounded-full bg-[color-mix(in_srgb,var(--color-success)_10%,transparent)] px-3 py-1.5 text-[0.8125rem] font-medium text-[var(--color-ink)]" title={t(`centre.card.${card.key}`)}>
        <Check className="size-3.5 shrink-0 text-[var(--color-success)]" aria-hidden />
        <Icon className="size-3.5 shrink-0 text-[var(--color-ink-subtle)]" aria-hidden />
        <span className="min-w-0 flex-1 truncate">{t(`centre.card.${card.key}`)}</span>
        <span className={cn('tabular shrink-0 text-[var(--color-ink-subtle)]')}>{card.count ?? '✓'}</span>
      </Link>
    </li>
  )
}
