import { CalendarCheck, CircleCheck, CircleDashed, Flame, Inbox, Megaphone, MessageCircle, ShieldCheck, TriangleAlert, Wallet, XCircle } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card } from '@/components/ui'
import { cn } from '@/lib/cn'
import { formatCurrency, formatDate, formatRelative } from '@/lib/format'
import type { Lead, LeadAppointment } from '@/types/api'

type Tone = 'good' | 'warn' | 'bad' | 'neutral'
const COLOR: Record<Tone, string> = { good: 'var(--color-success)', warn: 'var(--color-warning)', bad: 'var(--color-danger)', neutral: 'var(--color-ink-muted)' }

export interface BriefStep { key: 'ad' | 'received' | 'contact' | 'qualify' | 'visit' | 'revenue'; Icon: LucideIcon; tone: Tone; state: 'done' | 'pending' | 'late' | 'lost'; value: string }
export interface BriefReason { key: string; tone: Tone; text: string }

type T = (key: string, options?: Record<string, unknown>) => string

const span = (minutes: number, t: T) => (Math.abs(minutes) < 60 ? t('leadBrief.min', { count: Math.max(Math.round(Math.abs(minutes)), 1) }) : t('leadBrief.hour', { count: Math.round(Math.abs(minutes) / 60) }))

/**
 * Why this customer matters now, from what the record already says: the first-contact clock, a broken promise, heat,
 * how long since anyone reached them, where they came from, the visits they had and whether they came back. Every line
 * is a fact on the lead; a lead that has none of them says there is nothing urgent, never an invented reason.
 */
export function briefReasons(lead: Lead, appointments: LeadAppointment[], t: T, lang: string): BriefReason[] {
  const out: BriefReason[] = []

  if (lead.sla) {
    const left = lead.sla.target_minutes - lead.sla.elapsed_minutes
    out.push(lead.sla.breached
      ? { key: 'sla', tone: 'bad', text: t('leadBrief.why.breached', { span: span(left, t) }) }
      : { key: 'sla', tone: 'warn', text: t('leadBrief.why.running', { span: span(left, t) }) })
  }
  if (lead.is_overdue) out.push({ key: 'overdue', tone: 'bad', text: t('leadBrief.why.overdue') })
  if (lead.temperature === 'hot') out.push({ key: 'hot', tone: 'warn', text: t('leadBrief.why.hot') })
  if (lead.is_priority) out.push({ key: 'priority', tone: 'bad', text: t('leadBrief.why.priority') })
  const reached = lead.last_contact_at ?? lead.first_contact_at
  out.push(reached
    ? { key: 'last', tone: 'neutral', text: t('leadBrief.why.lastContact', { when: formatRelative(reached, lang) }) }
    : { key: 'last', tone: 'warn', text: t('leadBrief.why.never') })

  const source = [lead.platform ? t(`platforms.${lead.platform}`, { defaultValue: lead.platform }) : null, lead.campaign_name].filter(Boolean).join(' · ')
  if (source) out.push({ key: 'source', tone: 'neutral', text: t('leadBrief.why.source', { source }) })

  const earlier = appointments.filter((a) => a.is_past && a.status !== 'cancelled').length
  if (earlier > 0) out.push({ key: 'visits', tone: 'neutral', text: t('leadBrief.why.visits', { count: earlier }) })
  if ((lead.re_engaged_count ?? 0) > 0) out.push({ key: 'returning', tone: 'neutral', text: t('leadBrief.why.returning', { count: lead.re_engaged_count }) })

  return out
}

/** The six places a customer passes through, from the ad to the money, each with where this one stands. */
export function briefSteps(lead: Lead, appointments: LeadAppointment[], t: T, lang: string, revenueHidden: boolean): BriefStep[] {
  const source = [lead.platform ? t(`platforms.${lead.platform}`, { defaultValue: lead.platform }) : null, lead.campaign_name].filter(Boolean).join(' · ')
  const contacted = lead.first_contact_at ?? lead.last_contact_at ?? null
  const qual = lead.qualification_status ?? 'unqualified'
  const live = appointments.filter((a) => a.scheduled_at && a.status !== 'cancelled')
  const upcoming = live.filter((a) => !a.is_past).toSorted((a, b) => String(a.scheduled_at).localeCompare(String(b.scheduled_at)))[0]
  const held = live.filter((a) => a.is_past).toSorted((a, b) => String(b.scheduled_at).localeCompare(String(a.scheduled_at)))[0]
  const won = Boolean(lead.won_at) || lead.status === 'won'
  const lost = Boolean(lead.lost_at) || lead.status === 'lost'

  return [
    { key: 'ad', Icon: Megaphone, tone: source ? 'good' : 'neutral', state: source ? 'done' : 'pending', value: source || '—' },
    { key: 'received', Icon: Inbox, tone: 'good', state: 'done', value: formatDate(lead.created_at, lang) },
    contacted
      ? { key: 'contact', Icon: MessageCircle, tone: 'good', state: 'done', value: formatDate(contacted, lang) }
      : { key: 'contact', Icon: MessageCircle, tone: lead.sla?.breached ? 'bad' : 'warn', state: lead.sla?.breached ? 'late' : 'pending', value: '—' },
    { key: 'qualify', Icon: ShieldCheck, tone: qual === 'qualified' ? 'good' : qual === 'not_qualified' ? 'bad' : 'neutral', state: qual === 'qualified' ? 'done' : qual === 'not_qualified' ? 'lost' : 'pending', value: t(`leadBrief.qual.${qual}`, { defaultValue: '—' }) },
    upcoming
      ? { key: 'visit', Icon: CalendarCheck, tone: 'warn', state: 'pending', value: formatDate(upcoming.scheduled_at, lang) }
      : held
        ? { key: 'visit', Icon: CalendarCheck, tone: 'good', state: 'done', value: formatDate(held.scheduled_at, lang) }
        : { key: 'visit', Icon: CalendarCheck, tone: 'neutral', state: 'pending', value: '—' },
    won
      ? { key: 'revenue', Icon: Wallet, tone: 'good', state: 'done', value: revenueHidden ? t('leadBrief.revenueHidden') : formatCurrency(lead.deal_value, 'SAR', lang) }
      : lost
        ? { key: 'revenue', Icon: Wallet, tone: 'bad', state: 'lost', value: lead.lost_reason?.label ?? '—' }
        : { key: 'revenue', Icon: Wallet, tone: 'neutral', state: 'pending', value: '—' },
  ]
}

const STATE_ICON: Record<BriefStep['state'], LucideIcon> = { done: CircleCheck, pending: CircleDashed, late: TriangleAlert, lost: XCircle }

export function LeadBrief({ lead, appointments, revenueHidden = false }: { lead: Lead; appointments: LeadAppointment[]; revenueHidden?: boolean }) {
  const { t, i18n } = useTranslation()
  const reasons = briefReasons(lead, appointments, t as T, i18n.language)
  const steps = briefSteps(lead, appointments, t as T, i18n.language, revenueHidden)

  return (
    <Card className="mb-4 p-3 sm:p-4" data-testid="lead-brief">
      <p className="mb-2 flex items-center gap-1.5 font-semibold"><Flame className="size-4 text-[var(--color-warning)]" aria-hidden />{t('leadBrief.title')}</p>
      <ul className="mb-3 flex flex-wrap gap-1.5" data-testid="brief-reasons">
        {reasons.map((r) => (
          <li key={r.key} data-tone={r.tone} className="max-w-full truncate rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium" title={r.text}
            style={{ background: `color-mix(in srgb, ${COLOR[r.tone]} 14%, transparent)`, color: COLOR[r.tone] }}>{r.text}</li>
        ))}
      </ul>
      <p className="t-caption mb-1.5">{t('leadBrief.journey')}</p>
      <ol className="grid grid-cols-3 gap-1.5 sm:grid-cols-6" data-testid="brief-journey">
        {steps.map(({ key, Icon, tone, state, value }) => {
          const Mark = STATE_ICON[state]

          return (
            <li key={key} data-step={key} data-state={state} className="min-w-0 rounded-xl border border-[var(--color-line)] p-2">
              <span className="flex items-center justify-between gap-1">
                <Icon className="size-4 shrink-0" style={{ color: COLOR[tone] }} aria-hidden />
                <Mark className={cn('size-3.5 shrink-0')} style={{ color: COLOR[tone] }} aria-label={t(`leadBrief.state.${state}`)} />
              </span>
              <p className="t-caption mt-1 truncate">{t(`leadBrief.step.${key}`)}</p>
              <p className="truncate text-[0.875rem] font-semibold tabular-nums" title={value}>{value}</p>
            </li>
          )
        })}
      </ol>
    </Card>
  )
}
