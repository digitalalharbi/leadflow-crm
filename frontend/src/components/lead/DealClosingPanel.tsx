import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Ban, CircleCheck, Clock, FileSignature, Flag, KeyRound, Plus, Trophy } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, ChoiceSelect, Input } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { confirmRevenue, createDealStep, decideDealStep, type DealMove, type DealStep, type DealStepKind, type Opportunity } from '@/features/realEstate'
import { fetchLostReasons } from '@/features/leads'
import { useApiError } from '@/hooks/useApiError'
import { can, useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'
import { formatCurrency, formatDateTime } from '@/lib/format'
import { cn } from '@/lib/cn'

const ICON: Record<DealStepKind, LucideIcon> = { offer: FileSignature, booking: KeyRound, closing: Trophy }
const TONE: Record<DealStep['status'], string> = {
  open: 'bg-[var(--color-info-soft)] text-[var(--color-info)]', accepted: 'bg-[var(--color-success-soft)] text-[var(--color-success)]', done: 'bg-[var(--color-success-soft)] text-[var(--color-success)]',
  rejected: 'bg-[var(--color-danger-soft)] text-[var(--color-danger)]', withdrawn: 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]', cancelled: 'bg-[var(--color-danger-soft)] text-[var(--color-danger)]',
}

type Form = null | 'offer' | 'booking' | 'reject' | 'withdraw' | 'cancel' | 'close' | 'lost' | 'revenue'
const NEEDS_REASON: Form[] = ['reject', 'withdraw', 'cancel']

/** Days left on a hold, or null when it has no clock (confirmed, or not a hold). */
export function holdLeft(validUntil: string | null, now = Date.now()): number | null {
  if (!validUntil) return null

  return Math.ceil((new Date(validUntil).getTime() - now) / 86_400_000)
}

/**
 * Offer → booking → closing for one customer, on the opportunity itself. What a person may press next is what the
 * server says (`moves`), a refusal, a withdrawal, a cancellation and a loss each ask for their reason before they can be
 * sent, and a sale asks for the figure — the revenue the owner report reads is that figure, never a unit's list price.
 */
export function DealClosingPanel({ o }: { o: Opportunity }) {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const [form, setForm] = useState<Form>(null)
  const [target, setTarget] = useState<DealStep | null>(null)
  const [amount, setAmount] = useState('')
  const [days, setDays] = useState('7')
  const [reason, setReason] = useState('')
  const [lostReason, setLostReason] = useState('')

  const lang = i18n.language
  const leadId = o.lead.id
  const closed = o.lead.status === 'won' || o.lead.status === 'lost'
  const openOffer = o.steps.find((s) => s.kind === 'offer' && s.status === 'open')
  const openBooking = o.steps.find((s) => s.kind === 'booking' && (s.status === 'open' || s.status === 'accepted'))
  const lost = useQuery({ queryKey: ['lost-reasons'], queryFn: fetchLostReasons, enabled: form === 'lost' })
  const canRevenue = can.has(user, 'revenue.view')

  const reset = () => { setForm(null); setTarget(null); setAmount(''); setReason(''); setLostReason(''); setDays('7') }
  const done = () => {
    reset()
    toast(t('dealClosing.done'), 'success')
    void queryClient.invalidateQueries({ queryKey: ['opportunity'] })
    void queryClient.invalidateQueries({ queryKey: ['lead', leadId] })
    void queryClient.invalidateQueries({ queryKey: ['reservations'] })
  }
  const fail = (caught: unknown) => toast(translateError(caught), 'error')

  const create = useMutation({ mutationFn: createDealStep.bind(null, leadId), onSuccess: done, onError: fail })
  const decide = useMutation({ mutationFn: (p: { step: DealStep; decision: DealMove; reason?: string; days?: number; deal_value?: number }) => decideDealStep(leadId, p.step.id, { decision: p.decision, reason: p.reason, days: p.days, deal_value: p.deal_value }), onSuccess: done, onError: fail })
  const revenue = useMutation({ mutationFn: () => confirmRevenue(leadId, { amount: Number(amount) }), onSuccess: done, onError: fail })
  const busy = create.isPending || decide.isPending || revenue.isPending

  const open = (next: Form, step: DealStep | null = null) => { setForm(next); setTarget(step); setReason(''); setAmount(next === 'booking' && openOffer?.amount ? String(openOffer.amount) : step?.amount ? String(step.amount) : '') }

  const canSend = (() => {
    if (!form) return false
    if (NEEDS_REASON.includes(form)) return reason.trim().length > 0
    if (form === 'close' || form === 'revenue') return Number(amount) > 0
    if (form === 'lost') return lostReason !== ''
    return true
  })()

  const send = () => {
    const money = amount !== '' ? Number(amount) : undefined

    if (form === 'offer') create.mutate({ kind: 'offer', amount: money, valid_days: Number(days), property_id: o.unit?.id })
    else if (form === 'booking') create.mutate({ kind: 'booking', amount: money, hold_days: Number(days), property_id: o.unit?.id })
    else if (form === 'lost') create.mutate({ kind: 'lost', lost_reason_id: lostReason, note: reason.trim() || undefined })
    else if (form === 'revenue') revenue.mutate()
    else if (target && form === 'close') decide.mutate({ step: target, decision: 'close', deal_value: Number(amount) })
    else if (target && (form === 'reject' || form === 'withdraw' || form === 'cancel')) decide.mutate({ step: target, decision: form, reason: reason.trim() })
  }

  const move = (step: DealStep, decision: DealMove) => {
    if (decision === 'reject' || decision === 'withdraw' || decision === 'cancel' || decision === 'close') return open(decision, step)
    decide.mutate({ step, decision, days: decision === 'extend' ? 3 : undefined })
  }

  return (
    <div className="space-y-2" data-testid="deal-panel">
      {o.steps.length > 0 && (
        <ul className="space-y-1.5" data-testid="deal-steps">
          {o.steps.map((s) => {
            const Icon = ICON[s.kind]
            const left = s.kind === 'booking' && s.status === 'open' ? holdLeft(s.valid_until) : null

            return (
              <li key={s.id} className="flex min-w-0 flex-wrap items-center gap-1.5 rounded-xl bg-[var(--color-surface-muted)] px-2 py-1.5" data-testid={`deal-step-${s.kind}`} data-status={s.status}>
                <Icon className="size-4 shrink-0 text-[var(--color-ink-muted)]" aria-hidden />
                <span className="t-small font-semibold">{t(`dealClosing.kind.${s.kind}`)}</span>
                <span className={cn('rounded-full px-2 py-0.5 text-[0.75rem] font-medium', TONE[s.status])}>{t(`dealClosing.status.${s.status}`)}</span>
                {s.amount !== null && <span className="t-caption tabular-nums">{formatCurrency(s.amount, 'SAR', lang)}</span>}
                {left !== null && (
                  <span className={cn('t-caption inline-flex items-center gap-1', left <= 1 && 'text-[var(--color-danger)]')} title={formatDateTime(s.valid_until, lang)} data-testid="deal-hold-left">
                    <Clock className="size-3" aria-hidden />{left > 0 ? t('dealClosing.daysLeft', { count: left }) : t('dealClosing.expiring')}
                  </span>
                )}
                {s.reason && <span className="t-caption min-w-0 max-w-full truncate" title={s.reason}>· {s.reason}</span>}
                <span className="ms-auto flex flex-wrap gap-1">
                  {s.moves.map((m) => (
                    <Button key={m} size="sm" variant={m === 'close' ? 'primary' : 'secondary'} disabled={busy} onClick={() => move(s, m)} data-testid={`deal-move-${s.kind}-${m}`}>{t(`dealClosing.move.${m}`)}</Button>
                  ))}
                </span>
              </li>
            )
          })}
        </ul>
      )}

      {!closed && !form && (
        <div className="flex flex-wrap gap-1.5" data-testid="deal-actions">
          {!openOffer && !openBooking && <Button size="sm" variant="secondary" icon={<Plus className="size-4" aria-hidden />} onClick={() => open('offer')} data-testid="deal-new-offer">{t('dealClosing.newOffer')}</Button>}
          {!openBooking && <Button size="sm" variant="secondary" icon={<KeyRound className="size-4" aria-hidden />} onClick={() => open('booking')} data-testid="deal-new-booking">{t('dealClosing.newBooking')}</Button>}
          <Button size="sm" variant="ghost" icon={<Flag className="size-4" aria-hidden />} onClick={() => open('lost')} data-testid="deal-lose">{t('dealClosing.lose')}</Button>
        </div>
      )}

      {o.lead.status === 'won' && canRevenue && !o.confirmed_revenue && !form && (
        <Button size="sm" variant="secondary" icon={<CircleCheck className="size-4" aria-hidden />} onClick={() => open('revenue')} data-testid="deal-confirm-revenue">{t('dealClosing.confirmRevenue')}</Button>
      )}
      {o.confirmed_revenue && (
        <p className="t-caption flex items-center gap-1" data-testid="deal-revenue-confirmed"><CircleCheck className="size-3.5 text-[var(--color-success)]" aria-hidden />{t('dealClosing.revenueConfirmed')} <span className="tabular-nums">{formatCurrency(o.confirmed_revenue.amount, 'SAR', lang)}</span></p>
      )}

      {form && (
        <div className="space-y-2 rounded-xl border border-[var(--color-line)] p-2" data-testid={`deal-form-${form}`}>
          <p className="t-small flex items-center gap-1.5 font-semibold">{form === 'lost' ? <Ban className="size-4" aria-hidden /> : null}{t(`dealClosing.form.${form}`)}</p>

          {(form === 'offer' || form === 'booking') && (
            <>
              <Input type="number" inputMode="decimal" min={0} dir="ltr" label={t('dealClosing.amount')} value={amount} onChange={(e) => setAmount(e.target.value)} data-testid="deal-amount" />
              <OptionChips label={t(form === 'offer' ? 'dealClosing.validFor' : 'dealClosing.holdFor')} testId="deal-days" value={days} onChange={setDays}
                options={(form === 'offer' ? [3, 7, 14, 30] : [1, 3, 7, 14]).map((n) => ({ key: String(n), label: t('dealClosing.days', { count: n }) }))} />
            </>
          )}

          {(form === 'close' || form === 'revenue') && (
            <Input type="number" inputMode="decimal" min={1} required dir="ltr" label={t('dealClosing.saleValue')} value={amount} onChange={(e) => setAmount(e.target.value)} data-testid="deal-sale-value" />
          )}

          {NEEDS_REASON.includes(form) && (
            <Input required label={t('dealClosing.reason')} value={reason} maxLength={255} onChange={(e) => setReason(e.target.value)} data-testid="deal-reason" />
          )}

          {form === 'lost' && (
            <ChoiceSelect label={t('dealClosing.lostReason')} required value={lostReason} onChange={(e) => setLostReason(e.target.value)} data-testid="deal-lost-reason">
              <option value="">{t('dealClosing.chooseReason')}</option>
              {(lost.data ?? []).map((r) => <option key={r.id} value={r.id}>{r.label}</option>)}
            </ChoiceSelect>
          )}

          <div className="flex gap-1.5">
            <Button size="sm" disabled={!canSend} loading={busy} onClick={send} data-testid="deal-send">{t('dealClosing.send')}</Button>
            <Button size="sm" variant="ghost" onClick={reset} data-testid="deal-cancel-form">{t('common.cancel')}</Button>
          </div>
        </div>
      )}
    </div>
  )
}
