import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { BadgeCheck, CalendarPlus, Check, Handshake, KeyRound, Undo2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Badge, Button, Input } from '@/components/ui'
import { CompactRow } from '@/components/ui/CompactRow'
import { RowShell } from '@/components/visits/RowShell'
import type { Tone } from '@/components/visual/tones'
import { OptionChips } from '@/components/boards/FilterChips'
import { actOnReservation, type Reservation, type ReservationStatus } from '@/features/visits'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatCurrency } from '@/lib/format'
import { HoldTimer } from './HoldTimer'

const TONE: Record<ReservationStatus, 'info' | 'success' | 'warning' | 'danger' | 'neutral'> = {
  pending: 'warning', confirmed: 'info', converted: 'success', cancelled: 'neutral', expired: 'danger',
}

/** A unit held for a lead, with the three things that can happen to it. */
export function ReservationCard({ reservation, className }: { reservation: Reservation; className?: string }) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const navigate = useNavigate()

  // A sale counts by its figure: the unit's price to start from, the person's to confirm.
  const [converting, setConverting] = useState(false)
  const [value, setValue] = useState(reservation.property?.price != null ? String(reservation.property.price) : '')

  const [releasing, setReleasing] = useState(false)
  const [why, setWhy] = useState('')
  const reasons = ['noDeposit', 'changedMind', 'unitSold', 'other'].map((key) => ({ key, label: t(`visits.releaseReason.${key}`) }))

  type Action = 'confirm' | 'extend' | 'release' | 'convert'
  const act = useMutation({
    mutationFn: (action: Action) => actOnReservation(reservation.id, action, action === 'convert' ? { deal_value: Number(value) } : action === 'extend' ? { days: 3 } : action === 'release' ? { reason: reasons.find((r) => r.key === why)?.label } : {}),
    onSuccess: (_, action) => {
      setConverting(false)
      setReleasing(false)
      toast(t(`visits.reservationDone.${action}`), 'success')
      void queryClient.invalidateQueries({ queryKey: ['reservations'] })
      void queryClient.invalidateQueries({ queryKey: ['work-next'] })
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const has = (move: 'confirm' | 'extend' | 'release' | 'convert') => reservation.moves.includes(move)

  const decision = reservation.status === 'pending' ? t('visits.now.resPending')
    : reservation.status === 'confirmed' ? t('visits.now.resConfirmed')
      : reservation.status === 'converted' ? t('visits.reservationStatus.converted') : t(`visits.reservationStatus.${reservation.status}`)
  const lapsing = reservation.status === 'pending' && reservation.expires_at !== null && new Date(reservation.expires_at).getTime() - Date.now() < 86_400_000
  const tone: Tone = lapsing ? 'bad' : reservation.status === 'pending' ? 'warn' : reservation.status === 'confirmed' ? 'good' : 'neutral'

  return (
    <RowShell className={className} testId={`reservation-${reservation.id}`} status={reservation.status} tone={tone} row={(
      <CompactRow
        title={reservation.lead?.full_name ?? '—'}
        subtitle={[reservation.project?.name, reservation.property?.title].filter(Boolean).join(' · ') || t('visits.noUnit')}
        tone={tone}
        icon={KeyRound}
        mark={decision}
        figure={reservation.property?.price != null ? formatCurrency(reservation.property.price, 'SAR', i18n.language) : undefined}
        onOpen={reservation.lead ? () => navigate(`/leads/${reservation.lead?.id}`) : undefined}
        action={(
          <span className="flex flex-wrap items-center justify-end gap-1">
            {reservation.status === 'pending' && <HoldTimer reservedAt={reservation.reserved_at} expiresAt={reservation.expires_at} />}
            <Badge tone={TONE[reservation.status]} testId="reservation-status">{t(`visits.reservationStatus.${reservation.status}`)}</Badge>
        <>
        {has('confirm') && <Button size="sm" icon={<BadgeCheck className="size-3.5" aria-hidden />} loading={act.isPending} onClick={() => act.mutate('confirm')} data-testid="reservation-confirm">{t('visits.reservationConfirm')}</Button>}
        {has('convert') && <Button size="sm" variant="secondary" icon={<Handshake className="size-3.5" aria-hidden />} onClick={() => setConverting(true)} data-testid="reservation-convert">{t('visits.reservationConvert')}</Button>}
        {has('extend') && <Button size="sm" variant="secondary" icon={<CalendarPlus className="size-3.5" aria-hidden />} loading={act.isPending} onClick={() => act.mutate('extend')} data-testid="reservation-extend">{t('visits.reservationExtend')}</Button>}
        {has('release') && <Button size="sm" variant="ghost" icon={<Undo2 className="size-3.5" aria-hidden />} onClick={() => setReleasing(true)} data-testid="reservation-release">{t('visits.reservationRelease')}</Button>}
        {reservation.status === 'converted' && <span className="t-caption inline-flex items-center gap-1"><Check className="size-3.5" aria-hidden />{t('visits.reservationStatus.converted')}</span>}
        </>
          </span>
        )}
      />
      )}>
      {releasing && (
        <div className="mt-2 space-y-2" data-testid="reservation-release-form">
          <OptionChips label={t('visits.reservationRelease')} testId="reservation-release-reason" value={why} onChange={setWhy} options={reasons} />
          <div className="flex gap-2">
            <Button size="sm" loading={act.isPending} disabled={!why} onClick={() => act.mutate('release')} data-testid="reservation-release-confirm">{t('visits.reservationRelease')}</Button>
            <Button type="button" size="sm" variant="ghost" onClick={() => setReleasing(false)}>{t('common.cancel')}</Button>
          </div>
        </div>
      )}

      {converting && (
        <form
          className="mt-2 flex flex-wrap items-end gap-2"
          data-testid="reservation-convert-form"
          onSubmit={(event) => {
            event.preventDefault()
            act.mutate('convert')
          }}
        >
          <div className="min-w-40 flex-1">
            <Input label={t('visits.dealValue')} type="number" min={1} inputMode="decimal" dir="ltr" value={value} onChange={(event) => setValue(event.target.value)} data-testid="reservation-deal-value" />
          </div>
          <Button type="submit" size="sm" loading={act.isPending} disabled={!(Number(value) > 0)} data-testid="reservation-convert-confirm">{t('visits.reservationConvert')}</Button>
          <Button type="button" size="sm" variant="ghost" onClick={() => setConverting(false)}>{t('common.cancel')}</Button>
        </form>
      )}

    </RowShell>
  )
}
