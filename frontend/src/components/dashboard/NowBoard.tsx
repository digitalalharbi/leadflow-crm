import { AlarmClock, ArrowLeft, Flame, GitBranch, PhoneCall, UserX } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { ChangePill, Hint, pctChange } from '@/components/boards'
import { formatNumber, initials } from '@/lib/format'
import { cn } from '@/lib/cn'
import { TONE_INK, TONE_TINT, type Tone } from '@/components/visual/tones'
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

  // One panel, one row per decision: the page used to stack five tall cards, which on a phone was the first two screens.
  return (
    <ul className="grid grid-cols-2 gap-px overflow-hidden rounded-[var(--radius-card)] bg-[var(--color-line)] shadow-[var(--shadow-card)] md:gap-0 md:bg-[var(--color-surface)] xl:grid-cols-3" data-testid="now-board">
      {cards.map((card) => (
        <li key={card.key} className={cn('min-w-0 bg-[var(--color-surface)] max-md:[&:last-child:nth-child(odd)]:col-span-2 md:border-b md:border-[var(--color-line)] md:[&:nth-last-child(-n+2)]:border-b-0 xl:[&:nth-last-child(-n+2)]:border-b xl:[&:nth-last-child(-n+3)]:border-b-0', card.key === 'movement' && 'max-md:col-span-2')}>
          <NowCard card={card} data={data} />
        </li>
      ))}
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
  const ink = TONE_INK[{ ok: 'good', hold: 'warn', bad: 'bad' }[card.state] as Tone]
  const why = card.key === 'movement' ? null : t(`home.now.${card.key}.why`, { count: card.count ?? 0, today: data.today.follow_ups_today, minutes })
  const doText = t(quiet ? 'home.now.clear' : `home.now.${card.key}.do`)

  return (
    <div className="flex min-w-0 flex-col gap-1 px-3 py-2" data-testid={`now-${card.key}`} data-state={card.state} style={{ boxShadow: `inset 3px 0 0 ${ink}` }}>
      <div className="flex min-w-0 items-center gap-2">
        <Icon className="size-4 shrink-0 max-sm:hidden" style={{ color: ink }} aria-hidden />
        <h3 className="min-w-0 flex-1 truncate text-[0.9375rem] font-semibold" title={why ?? t(`home.now.${card.key}.title`)}>{t(`home.now.${card.key}.title`)}</h3>
        <span className="max-sm:hidden"><Hint text={t(`home.now.${card.key}.hint`, { minutes })} /></span>
        {card.key === 'movement' && <ChangePill change={pctChange(card.count, previousRate)} />}
        {leads.length > 0 && (
          <span className="hidden min-w-0 shrink items-center -space-x-1.5 min-[420px]:flex rtl:space-x-reverse" data-testid={`now-${card.key}-leads`}>
            {leads.map((lead) => (
              <Link key={lead.id} to={`/leads/${lead.id}`} title={lead.full_name} aria-label={lead.full_name} className="pressable grid size-7 shrink-0 place-items-center rounded-full border border-[var(--color-surface)] bg-[var(--brand-soft)] text-[0.75rem] font-semibold text-[var(--brand-text)]">
                {initials(lead.full_name)}
              </Link>
            ))}
          </span>
        )}
        <span className="min-w-8 text-end text-[1.25rem] font-bold leading-none tabular-nums" style={{ color: ink }} dir="ltr" data-testid={`now-${card.key}-count`}>{num(card.count)}</span>
        <Link to={card.to} data-testid={`now-${card.key}-go`} title={doText} className="pressable inline-flex min-h-8 min-w-8 items-center justify-center gap-1.5 rounded-full text-[0.875rem] font-semibold sm:px-2.5" style={{ background: TONE_TINT[{ ok: 'good', hold: 'warn', bad: 'bad' }[card.state] as Tone], color: ink }}>
          <span className="sr-only sm:not-sr-only sm:max-w-28 sm:truncate">{doText}</span>
          <ArrowLeft className="size-4 shrink-0 ltr:rotate-180" aria-hidden />
        </Link>
      </div>
      {why !== null && <p className="hidden min-w-0 truncate text-[0.8125rem] text-[var(--color-ink-muted)] sm:block" title={why} data-testid={`now-${card.key}-why`}>{why}</p>}
      {card.key === 'movement' && <div data-testid={`now-${card.key}-why`}><Movement data={data} /></div>}
    </div>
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
    <ul className="grid grid-cols-3 gap-x-2 sm:flex sm:flex-wrap sm:gap-x-3 sm:gap-y-1" data-testid="now-movement-rows">
      {rows.map((row) => (
        <li key={row.key} className="flex min-w-0 flex-col sm:flex-row sm:items-center sm:gap-1.5">
          <span className="min-w-0 truncate text-[0.8125rem] text-[var(--color-ink-muted)] sm:text-[0.875rem]" title={t(`home.now.stage.${row.key}`)}>{t(`home.now.stage.${row.key}`)}</span>
          <span className="flex min-w-0 items-center gap-1.5">
            <span className="font-bold tabular-nums" dir="ltr">{formatNumber(row.value, i18n.language)}</span>
            <ChangePill change={pctChange(row.value, row.before)} />
          </span>
        </li>
      ))}
    </ul>
  )
}
