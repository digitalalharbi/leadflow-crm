import { AlarmClock, ArrowLeft, Flame, GitBranch, PhoneCall, UserX } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { ChangePill, Hint, pctChange } from '@/components/boards'
import { formatNumber, initials } from '@/lib/format'
import { BoardCard } from '@/components/ui'
import { can, useAuth } from '@/stores/auth'
import type { DashboardData, LeadListItem } from '@/types/api'

export type NowState = 'ok' | 'hold' | 'bad'

export interface NowCardSpec {
  key: 'sla' | 'hot' | 'tasks' | 'unassigned' | 'movement'
  icon: LucideIcon
  state: NowState
  /** Null shows a dash: never a made-up zero. */
  count: number | null
  /** Where the decision button goes: the list the count opens. */
  to: string
}

const RANK: Record<NowState, number> = { bad: 0, hold: 1, ok: 2 }

/**
 * What the board asks of this person, from the dashboard payload alone (every figure there is a
 * `LeadCounters` rule). Pure, so the order and the states are tested without drawing anything.
 * A card with nothing behind it is quiet (`ok`) and sinks below the cards that need a decision.
 */
export function nowCards(data: DashboardData, seesAll: boolean): NowCardSpec[] {
  const today = data.today
  const cards: NowCardSpec[] = [
    { key: 'sla', icon: PhoneCall, count: today.awaiting_first_contact, state: today.awaiting_first_contact > 0 ? 'bad' : 'ok', to: '/leads?awaiting_contact=1' },
    { key: 'hot', icon: Flame, count: data.summary.hot_leads, state: data.summary.hot_leads > 0 ? 'hold' : 'ok', to: '/leads?view=hot' },
    { key: 'tasks', icon: AlarmClock, count: today.follow_ups_overdue, state: today.follow_ups_overdue > 0 ? 'bad' : today.follow_ups_today > 0 ? 'hold' : 'ok', to: today.follow_ups_overdue > 0 ? '/follow-ups?bucket=overdue' : '/follow-ups?bucket=today' },
  ]
  if (seesAll) {
    cards.push({ key: 'unassigned', icon: UserX, count: data.summary.unassigned, state: data.summary.unassigned > 0 ? 'hold' : 'ok', to: '/leads?unassigned=true' })
  }
  cards.push({ key: 'movement', icon: GitBranch, count: data.summary.conversion_rate, state: 'ok', to: '/pipeline' })

  // Stable: equal states keep their order, so the screen does not reshuffle between refreshes.
  return cards.map((card, index) => ({ card, index })).sort((a, b) => RANK[a.card.state] - RANK[b.card.state] || a.index - b.index).map(({ card }) => card)
}

/**
 * The first thing on the home screen: one card per decision, in the colour of how urgent it is.
 * Each card has the same parts as an automation rule: a head, a box that says what happened, an
 * arrow, a box that says what to do (the button opens the list the count is made of), and a few of
 * the leads themselves. Managers also get the leads nobody owns; a rep sees only their own, because
 * the payload is already narrowed to them by the server.
 */
export function NowBoard({ data }: { data: DashboardData }) {
  const user = useAuth((s) => s.user)
  const cards = nowCards(data, can.seeAllLeads(user))

  return (
    <ul className="flex flex-wrap gap-3" data-testid="now-board">
      {cards.map((card) => {
        return (
          <li key={card.key} className="flex min-w-0 flex-1 basis-full sm:basis-[calc(50%-0.375rem)] xl:basis-[calc(33.333%-0.5rem)]">
            <NowCard card={card} data={data} />
          </li>
        )
      })}
    </ul>
  )
}

function leadsOf(key: NowCardSpec['key'], data: DashboardData): LeadListItem[] {
  if (key === 'sla') return data.awaiting_contact_leads ?? []
  if (key === 'hot') return data.hot_leads ?? []
  if (key === 'tasks') return data.overdue_leads ?? []

  return []
}

function NowCard({ card, data }: { card: NowCardSpec; data: DashboardData }) {
  const { t, i18n } = useTranslation()
  const Icon = card.icon
  const num = (v: number | null) => (v === null ? '—' : card.key === 'movement' ? `${v.toFixed(1)}%` : formatNumber(v, i18n.language))
  const c = data.comparison
  const previousRate = c && c.total > 0 ? (c.won / c.total) * 100 : null
  const leads = leadsOf(card.key, data).slice(0, 3)
  const minutes = data.today.first_contact_target_minutes
  const quiet = card.state === 'ok' && card.key !== 'movement'

  const TONE_OF = { ok: 'good', hold: 'warn', bad: 'bad' } as const
  const doText = t(quiet ? 'home.now.clear' : `home.now.${card.key}.do`)

  return (
    <BoardCard
      className="w-full"
      testId={`now-${card.key}`}
      attrs={{ 'data-state': card.state }}
      tone={TONE_OF[card.state]}
      icon={Icon}
      title={t(`home.now.${card.key}.title`)}
      badge={<><Hint text={t(`home.now.${card.key}.hint`, { minutes })} />{card.key === 'movement' && <ChangePill change={pctChange(card.count, previousRate)} />}</>}
      figure={<span dir="ltr" data-testid={`now-${card.key}-count`}>{num(card.count)}</span>}
      what={card.key === 'movement' ? <Movement data={data} /> : t(`home.now.${card.key}.why`, { count: card.count ?? 0, today: data.today.follow_ups_today, minutes })}
      whatTestId={`now-${card.key}-why`}
      decision={
        <Link to={card.to} data-testid={`now-${card.key}-go`} className="pressable inline-flex min-h-9 min-w-0 items-center gap-1.5 font-semibold">
          <span className="truncate" title={doText}>{doText}</span>
          <ArrowLeft className="size-4 shrink-0 ltr:rotate-180" aria-hidden />
        </Link>
      }
      foot={leads.length > 0 ? (
        <span className="flex min-w-0 flex-wrap gap-1.5" data-testid={`now-${card.key}-leads`}>
          {leads.map((lead) => (
            <Link key={lead.id} to={`/leads/${lead.id}`} className="pressable inline-flex min-w-0 max-w-full items-center gap-1.5 rounded-full border border-[var(--color-line)] px-1.5 py-0.5 hover:bg-[var(--color-surface-muted)]">
              <span className="grid size-6 shrink-0 place-items-center rounded-full bg-[var(--brand-soft)] text-[0.6875rem] font-semibold text-[var(--brand-text)]" aria-hidden>{initials(lead.full_name)}</span>
              <span className="min-w-0 max-w-32 truncate text-[0.875rem] font-medium" title={lead.full_name}>{lead.full_name}</span>
            </Link>
          ))}
        </span>
      ) : undefined}
    />
  )
}

/**
 * Pipeline movement: each stage's count against the same stage in the period before, as the
 * shared change pill. No previous period (or none of that stage before) is a dash, never a fall.
 */
function Movement({ data }: { data: DashboardData }) {
  const { t, i18n } = useTranslation()
  const c = data.comparison
  const rows: Array<{ key: string; value: number; before: number | null | undefined }> = [
    { key: 'qualified', value: data.summary.qualified, before: c?.qualified },
    { key: 'appointments', value: data.summary.appointments, before: c?.appointments },
    { key: 'won', value: data.summary.won, before: c?.won },
  ]

  return (
    <ul className="grid gap-1" data-testid="now-movement-rows">
      {rows.map((row) => (
        <li key={row.key} className="flex min-w-0 items-center gap-2">
          <span className="min-w-0 flex-1 truncate text-[0.875rem] text-[var(--color-ink-muted)]" title={t(`home.now.stage.${row.key}`)}>{t(`home.now.stage.${row.key}`)}</span>
          <span className="font-bold tabular-nums" dir="ltr">{formatNumber(row.value, i18n.language)}</span>
          <ChangePill change={pctChange(row.value, row.before)} />
        </li>
      ))}
    </ul>
  )
}
