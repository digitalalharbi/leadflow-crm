import { useEffect, useState } from 'react'
import { Delete } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Button, Modal } from '@/components/ui'
import { setExpectedValue } from '@/features/pipelineForecast'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

const PRESETS = [10_000, 25_000, 50_000, 100_000, 250_000, 500_000, 1_000_000]
const MAX_DIGITS = 9
const PAD = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '000', '0', 'back'] as const

/**
 * The expected value of a deal, entered with a thumb: chips for the usual amounts and a number pad.
 * Nothing to type on a keyboard, and "no value" is a choice of its own: a deal without a value is a
 * dash in the forecast, never a zero.
 */
export function ValueSheet({ lead, currency, onClose }: {
  lead: { id: string; name: string; value: number | null } | null
  currency: string
  onClose: () => void
}) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [digits, setDigits] = useState('')

  useEffect(() => {
    setDigits(lead?.value ? String(Math.round(lead.value)) : '')
  }, [lead])

  const save = useMutation({
    mutationFn: (value: number | null) => setExpectedValue(lead!.id, value),
    onSuccess: () => {
      // The forecast, the board and the lists share the ['pipeline'] and ['leads'] prefixes.
      void queryClient.invalidateQueries({ queryKey: ['pipeline'] })
      void queryClient.invalidateQueries({ queryKey: ['leads'] })
      toast(t('common.saved'), 'success')
      onClose()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const press = (key: (typeof PAD)[number]) => {
    setDigits((current) => {
      if (key === 'back') return current.slice(0, -1)
      const next = (current === '' && (key === '0' || key === '000')) ? '' : current + key

      return next.length > MAX_DIGITS ? current : next
    })
  }

  const amount = digits === '' ? null : Number(digits)

  return (
    <Modal
      open={Boolean(lead)}
      onClose={onClose}
      size="sm"
      title={t('pipelineForecast.valueTitle')}
      footer={
        <>
          {lead?.value != null && (
            <Button variant="ghost" loading={save.isPending} onClick={() => save.mutate(null)} data-testid="value-remove">{t('pipelineForecast.removeValue')}</Button>
          )}
          <Button disabled={amount === null || amount === lead?.value} loading={save.isPending} onClick={() => save.mutate(amount)} data-testid="value-save">{t('common.save')}</Button>
        </>
      }
    >
      <div className="space-y-3">
        <p className="truncate text-[1rem] font-medium" title={lead?.name}>{lead?.name}</p>

        <div className="rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] px-4 py-3 text-center" aria-live="polite">
          <span className="text-[1.75rem] font-bold tabular-nums" dir="ltr" data-testid="value-display">{amount === null ? '—' : formatNumber(amount, i18n.language)}</span>
          <span className="ms-1.5 text-[0.9375rem] text-[var(--color-ink-muted)]">{currency}</span>
        </div>

        <div role="group" aria-label={t('pipelineForecast.presets')} className="flex flex-wrap gap-1.5">
          {PRESETS.map((preset) => (
            <button
              key={preset}
              type="button"
              aria-pressed={amount === preset}
              data-testid={`value-preset-${preset}`}
              onClick={() => setDigits(String(preset))}
              className={cn(
                'pressable min-h-9 rounded-full px-3 text-[0.9375rem] font-medium tabular-nums',
                amount === preset ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
              )}
            >
              <span dir="ltr">{formatNumber(preset, i18n.language)}</span>
            </button>
          ))}
        </div>

        <div className="grid grid-cols-3 gap-1.5" dir="ltr" data-testid="value-pad">
          {PAD.map((key) => (
            <button
              key={key}
              type="button"
              aria-label={key === 'back' ? t('pipelineForecast.erase') : key}
              data-testid={`value-key-${key}`}
              onClick={() => press(key)}
              className="pressable grid min-h-12 place-items-center rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] text-[1.25rem] font-semibold tabular-nums"
            >
              {key === 'back' ? <Delete className="size-5" aria-hidden /> : key}
            </button>
          ))}
        </div>
      </div>
    </Modal>
  )
}
