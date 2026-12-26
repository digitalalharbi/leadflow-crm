import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'
import { useUi } from '@/stores/ui'
import type { Density } from '@/lib/density'

const OPTIONS: Density[] = ['compact', 'comfortable']

/** Two chips, no list: compact is the default, comfortable the person's own choice, remembered on the device. */
export function DensityToggle({ testId = 'density-toggle' }: { testId?: string }) {
  const { t } = useTranslation()
  const density = useUi((s) => s.density)
  const setDensity = useUi((s) => s.setDensity)

  return (
    <div role="group" aria-label={t('density.label')} data-testid={testId} className="inline-flex gap-1">
      {OPTIONS.map((option) => (
        <button key={option} type="button" aria-pressed={density === option} data-testid={`density-${option}`} onClick={() => setDensity(option)} className={cn('min-h-[var(--row-h)] rounded-full px-3 text-[0.9375rem] font-semibold', density === option ? 'bg-[var(--brand)] text-white' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
          {t(`density.${option}`)}
        </button>
      ))}
    </div>
  )
}
