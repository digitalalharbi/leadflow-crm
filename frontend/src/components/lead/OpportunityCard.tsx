import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Banknote, Building2, CalendarCheck, CalendarX2, CircleCheck, ClipboardList, Flag, Handshake, KeyRound, MessageCircle, PhoneCall, ShieldAlert, ShieldCheck, Sparkles, UserPlus } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Badge, Card, CardBody, CardHeader, Skeleton } from '@/components/ui'
import { DealClosingPanel } from '@/components/lead/DealClosingPanel'
import { fetchOpportunity, type MilestoneKey, type Opportunity, type OpportunityUnit } from '@/features/realEstate'
import { formatCurrency, formatDateTime } from '@/lib/format'
import { cn } from '@/lib/cn'

const ICON: Record<MilestoneKey, LucideIcon> = {
  inbound: UserPlus, first_attempt: PhoneCall, contacted: MessageCircle, qualified: Sparkles, visit_booked: CalendarCheck,
  visit_done: CircleCheck, negotiation: Handshake, reservation: KeyRound, closed: Flag,
}

const PRIORITY_TONE = { high: 'success', medium: 'info', low: 'neutral' } as const

function Dash({ value, currency, lang }: { value: number | null; currency: string; lang: string }) {
  return <span className="tabular-nums">{value === null ? '—' : formatCurrency(value, currency, lang)}</span>
}

function UnitLine({ unit, lang, t }: { unit: OpportunityUnit; lang: string; t: (key: string, opts?: Record<string, unknown>) => string }) {
  const Shield = unit.availability.verified ? ShieldCheck : ShieldAlert
  const tip = unit.availability.verified
    ? t('realEstate.unit.verifiedBy', { source: t(`realEstate.unit.source.${unit.availability.source}`), at: formatDateTime(unit.availability.verified_at, lang) })
    : t('realEstate.unit.unverified')

  return (
    <div className="flex min-w-0 flex-wrap items-center gap-1.5" data-testid={`opp-unit-${unit.code}`}>
      <Building2 className="size-4 shrink-0 text-[var(--color-ink-muted)]" aria-hidden />
      <span className="t-small min-w-0 max-w-[14rem] truncate font-semibold" title={unit.title ?? unit.code}>{unit.title ?? unit.code}</span>
      <Badge tone={unit.status === 'available' ? 'success' : 'warning'}>{t(`propertyUnits.status.${unit.status}`)}</Badge>
      <span title={tip} aria-label={tip} className={cn('inline-flex', unit.availability.verified ? 'text-[var(--color-success)]' : 'text-[var(--color-warning)]')}>
        <Shield className="size-4" aria-hidden />
      </span>
      {unit.price !== null && <span className="t-caption tabular-nums">{formatCurrency(unit.price, 'SAR', lang)}</span>}
    </div>
  )
}

/**
 * One customer's real-estate opportunity on one screen: where they are on the path, what they asked
 * for, the unit and whether anyone has confirmed it is free, the three money figures kept apart, and
 * today's one thing to do. Nothing here is computed from a unit's price; a missing figure is a dash.
 */
export function OpportunityCard({ leadId, version }: { leadId: string; version?: number }) {
  const { t, i18n } = useTranslation()
  const [all, setAll] = useState(false)
  const { data, isLoading } = useQuery({ queryKey: ['opportunity', leadId, version], queryFn: () => fetchOpportunity(leadId), retry: false })

  if (isLoading) return <Skeleton className="h-40" />
  if (!data?.template) return null

  const o: Opportunity = data
  const lang = i18n.language
  const nextKey = o.milestones.find((m) => m.applies && m.at === null)?.key
  const history = all ? o.history : o.history.slice(0, 5)

  return (
    <Card data-testid="opportunity-card">
      <CardHeader
        title={t('realEstate.title')}
        action={
          <div className="flex flex-wrap items-center gap-1.5">
            {o.project && <Badge tone="neutral">{o.project.name}</Badge>}
            <span title={o.priority.reasons.map((r) => `${t(`realEstate.reason.${r.key}`)} ${r.points > 0 ? '+' : ''}${r.points}`).join('\n') || t('realEstate.priority.none')} data-testid="opp-priority">
              <Badge tone={o.priority.level ? PRIORITY_TONE[o.priority.level] : 'neutral'}>{t(`realEstate.priority.${o.priority.level ?? 'unrated'}`)}</Badge>
            </span>
          </div>
        }
      />
      <CardBody className="space-y-3">
        <ol className="grid grid-cols-9 gap-0.5" data-testid="opp-milestones" aria-label={t('realEstate.path')}>
          {o.milestones.map((m) => {
            const Icon = m.key === 'visit_done' && m.result === 'no_show' ? CalendarX2 : ICON[m.key]
            const done = m.at !== null
            const label = m.key === 'visit_done' && m.result === 'no_show' ? t('realEstate.milestone.no_show') : t(`realEstate.milestone.${m.key}`)

            return (
              <li key={m.key} title={`${label}${done ? ` · ${formatDateTime(m.at, lang)}` : ''}`} data-testid={`opp-step-${m.key}`} data-state={!m.applies ? 'skipped' : done ? 'done' : m.key === nextKey ? 'next' : 'todo'}
                className={cn('flex min-w-0 flex-col items-center gap-0.5', !m.applies && 'opacity-30')}>
                <span className={cn('grid size-7 place-items-center rounded-full',
                  done ? (m.result === 'no_show' ? 'bg-[var(--color-danger)] text-white' : 'bg-[var(--brand)] text-[var(--brand-ink)]') : m.key === nextKey ? 'ring-2 ring-[var(--brand)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
                  <Icon className="size-3.5" aria-hidden />
                </span>
                <span className={cn('w-full truncate text-center text-[0.625rem]', m.key === nextKey ? 'font-semibold' : 'text-[var(--color-ink-muted)]')}>{label}</span>
              </li>
            )
          })}
        </ol>

        <div className="grid grid-cols-3 gap-2" data-testid="opp-values">
          {(['expected', 'reserved', 'realised'] as const).map((k) => (
            <div key={k} className="min-w-0 rounded-xl bg-[var(--color-surface-muted)] p-2 text-center" data-testid={`opp-value-${k}`}>
              <p className="t-caption flex items-center justify-center gap-1 truncate" title={t(`realEstate.value.${k}Hint`)}><Banknote className="size-3 shrink-0" aria-hidden />{t(`realEstate.value.${k}`)}</p>
              <p className="t-small truncate font-bold"><Dash value={o.value[k]} currency="SAR" lang={lang} /></p>
            </div>
          ))}
        </div>

        {o.unit ? (
          <div className="space-y-1">
            <UnitLine unit={o.unit} lang={lang} t={t} />
            {o.unit.can_offer === false && <p className="t-caption flex items-center gap-1 text-[var(--color-danger)]" data-testid="opp-cannot-offer"><ShieldAlert className="size-3.5" aria-hidden />{t('realEstate.unit.cannotOffer')}</p>}
          </div>
        ) : (
          <p className="t-caption">{t('realEstate.unit.none')}</p>
        )}

        {o.candidates.length > 0 && (
          <ul className="flex flex-wrap gap-1.5" data-testid="opp-candidates" aria-label={t('realEstate.candidates')}>
            {o.candidates.map((c) => (
              <li key={c.id} className="t-caption inline-flex max-w-full items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-1" title={`${c.title ?? c.code}${c.availability.verified ? '' : ` · ${t('realEstate.unit.unverified')}`}`}>
                {c.availability.verified ? <ShieldCheck className="size-3 shrink-0 text-[var(--color-success)]" aria-hidden /> : <ShieldAlert className="size-3 shrink-0 text-[var(--color-warning)]" aria-hidden />}
                <span className="truncate">{c.code}</span>
                {c.price !== null && <span className="tabular-nums">{formatCurrency(c.price, 'SAR', lang)}</span>}
              </li>
            ))}
          </ul>
        )}

        <DealClosingPanel o={o} />

        {o.today_task && (
          <p className={cn('t-small flex items-center gap-1.5 rounded-xl p-2', o.today_task.overdue ? 'bg-[var(--color-danger-soft)] text-[var(--color-danger)]' : 'bg-[var(--color-surface-muted)]')} data-testid="opp-task">
            <ClipboardList className="size-4 shrink-0" aria-hidden />
            <span className="min-w-0 flex-1 truncate" title={o.today_task.title ?? ''}>{o.today_task.title ?? t(`realEstate.task.${o.today_task.kind}`)}</span>
            <span className="tabular-nums" dir="ltr">{formatDateTime(o.today_task.due_at, lang)}</span>
          </p>
        )}

        {o.loss && (
          <p className="t-small flex items-center gap-1.5 rounded-xl bg-[var(--color-danger-soft)] p-2 text-[var(--color-danger)]" data-testid="opp-loss">
            <Flag className="size-4 shrink-0" aria-hidden />
            <span className="min-w-0 truncate" title={o.loss.note ?? undefined}>{o.loss.reason ?? t('realEstate.noReason')}</span>
          </p>
        )}

        {o.history.length > 0 && (
          <div data-testid="opp-history">
            <ul className="space-y-1">
              {history.map((h, i) => (
                <li key={`${h.type}-${h.at}-${i}`} className="t-caption flex items-center gap-1.5">
                  <span className="size-1.5 shrink-0 rounded-full bg-[var(--brand)]" aria-hidden />
                  <span className="min-w-0 flex-1 truncate" title={h.note ?? undefined}>
                    {t(`realEstate.history.${h.type}`, { defaultValue: h.type })}{h.from && h.to ? ` ${h.from} ← ${h.to}`.replace('←', '→') : h.to ? ` ${h.to}` : ''}
                  </span>
                  <span className="tabular-nums" dir="ltr">{formatDateTime(h.at, lang)}</span>
                </li>
              ))}
            </ul>
            {o.history.length > 5 && (
              <button type="button" className="t-caption mt-1 underline" onClick={() => setAll((v) => !v)} data-testid="opp-history-toggle">{all ? t('realEstate.less') : t('realEstate.more', { count: o.history.length - 5 })}</button>
            )}
          </div>
        )}
      </CardBody>
    </Card>
  )
}
