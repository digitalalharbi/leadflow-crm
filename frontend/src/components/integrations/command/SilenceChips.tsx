import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { SILENCE_CHOICES, syncHealthQuery } from '@/features/syncHealth'
import { useApiError } from '@/hooks/useApiError'
import { apiPatch } from '@/lib/api'
import { cn } from '@/lib/cn'
import { useUi } from '@/stores/ui'

/**
 * How long this pushed source may stay quiet before the board calls it silent: one press on a chip, no list. Each
 * source keeps its own number; automatic goes back to the measured rate. A source we pull has none and draws nothing.
 */
export function SilenceChips({ integrationId }: { integrationId: string | null }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const translateError = useApiError()
  const toast = useUi((s) => s.toast)
  const board = useQuery({ ...syncHealthQuery, enabled: Boolean(integrationId) })
  const silence = (board.data?.sources ?? []).find((source) => source.id === integrationId)?.silence

  const save = useMutation({
    mutationFn: (hours: number | null) => apiPatch(`/integrations/${integrationId}/silence`, { hours }),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: syncHealthQuery.queryKey }),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (!silence) return null

  const label = (hours: number | null) => (hours === null ? t('ifacts.silenceAuto') : hours % 24 === 0 ? t('ifacts.days', { n: hours / 24 }) : t('ifacts.hours', { n: hours }))

  return (
    <div className="flex flex-wrap items-center gap-1.5" data-testid="facts-silence" role="group" aria-label={t('ifacts.silenceAfter')}>
      <span className="text-[0.8125rem] text-[var(--color-ink-muted)]">{t('ifacts.silenceAfter')}</span>
      {SILENCE_CHOICES.map((hours) => {
        const on = hours === silence.owner
        return (
          <button
            key={hours ?? 'auto'}
            type="button"
            disabled={save.isPending}
            aria-pressed={on}
            data-testid={`silence-${hours ?? 'auto'}`}
            onClick={() => !on && save.mutate(hours)}
            className={cn('pressable rounded-full px-2 py-1 text-[0.8125rem] tabular-nums', on ? 'bg-[var(--brand)] text-white' : 'bg-[var(--color-chrome-fill)]')}
          >
            {label(hours)}
          </button>
        )
      })}
    </div>
  )
}
