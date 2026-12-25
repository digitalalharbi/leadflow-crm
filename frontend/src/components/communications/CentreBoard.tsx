import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { AlertTriangle, Check, CircleSlash, FileCheck2, Inbox as InboxIcon, Mail, Megaphone, MessageCircle, ShieldQuestion, UserRoundX } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow, StatusStrip, buttonClasses } from '@/components/ui'
import { type Tone } from '@/components/visual/tones'
import { spanOf } from '@/components/inbox/SlaClock'
import { fetchCentre, type CentreCard, type CentreCardKey, type CentreTone } from '@/features/communications'
import { SendRules } from '@/components/communications/SendRules'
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
    <section className="mb-3 space-y-2" data-testid="centre-board" data-attention={data.attention}>
      {ask.length > 0 && (
        <CompactList testId="centre-ask" label={t('centre.title')}>
          {ask.map((card) => <AskRow key={card.key} card={card} />)}
        </CompactList>
      )}
      {fine.length > 0 && (
        <StatusStrip
          tone="good"
          icon={Check}
          label={t('centre.fine')}
          count={fine.length}
          detail={fine.map((card) => t(`centre.card.${card.key}`)).join(' · ')}
          testId="centre-fine"
        />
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

function AskRow({ card }: { card: CentreCard }) {
  const { t } = useTranslation()
  const happened = useHappened()
  const tone = TONE[card.tone]
  const to = (card.slices?.[0] && FIX_LINK[card.slices[0].group]) || card.to

  return (
    <CompactRow
      testId={`centre-card-${card.key}`}
      tone={tone}
      mark={t(`centre.card.${card.key}`)}
      icon={ICON[card.key]}
      title={t(`centre.card.${card.key}`)}
      subtitle={card.required ? `${happened(card)} — ${t(`centre.required.${card.required.code}`)} (${t(`centre.actor.${card.required.actor}`)})` : happened(card)}
      figure={<span data-testid={`centre-count-${card.key}`}>{card.count ?? '—'}</span>}
      action={<Link to={to} className={buttonClasses('outline', 'sm')} data-testid={`centre-open-${card.key}`}>{t(`centre.open.${card.key}`)}</Link>}
    >
      <span className="sr-only" data-testid={`centre-happened-${card.key}`}>{happened(card)}</span>
      <span className="sr-only" data-testid={`centre-required-${card.key}`}>{card.required ? t(`centre.required.${card.required.code}`) : '—'}</span>
      {(card.slices?.length ?? 0) > 0 && (
        <span className="hidden shrink-0 gap-1 md:flex" data-testid={`centre-slices-${card.key}`}>
          {card.slices?.map((s) => <FailureReason key={s.group} {...s} plain />)}
        </span>
      )}
    </CompactRow>
  )
}
