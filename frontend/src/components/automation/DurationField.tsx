import { useState } from 'react'
import { AlertCircle, Check } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { cn } from '@/lib/cn'

export type DurationUnit = 'min' | 'hour' | 'day'

const UNIT_MINUTES: Record<DurationUnit, number> = { min: 1, hour: 60, day: 1440 }

/** The largest unit that divides the minutes evenly, so 180 reads "3 hours" and 90 stays "90 minutes". */
export function splitMinutes(minutes: number): { n: number; unit: DurationUnit } {
  if (minutes >= 1440 && minutes % 1440 === 0) return { n: minutes / 1440, unit: 'day' }
  if (minutes >= 60 && minutes % 60 === 0) return { n: minutes / 60, unit: 'hour' }

  return { n: minutes, unit: 'min' }
}

/** "٣ س": short label of a length of time, the same in chips and in rows. */
export function useDurationLabel() {
  const { t } = useTranslation()

  return (minutes: number) => {
    const { n, unit } = splitMinutes(minutes)

    return t(`automation.sequence.dur.${unit}`, { n })
  }
}

/** Why a typed value is refused, or null when it is a whole number of minutes inside the limits. */
export function durationProblem(raw: string, unit: DurationUnit, [min, max]: [number, number]): 'whole' | 'low' | 'high' | null {
  const n = Number(raw.replace(/[٠-٩]/g, (d) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(d))))

  if (raw.trim() === '' || !Number.isFinite(n) || !Number.isInteger(n) || n <= 0) return 'whole'

  const minutes = n * UNIT_MINUTES[unit]

  return minutes < min ? 'low' : minutes > max ? 'high' : null
}

/**
 * A length of time as chips: a few quick choices, and "custom" opening a number and a unit (chips, never a list),
 * checked against the server's limits before anything is saved.
 */
export function DurationField({ label, value, presets, limits, onCommit, testId, busy }: {
  label: string
  value: number
  presets: number[]
  /** Minutes, inclusive: [smallest, largest] the server accepts. */
  limits: [number, number]
  onCommit: (minutes: number) => void
  testId: string
  busy?: boolean
}) {
  const { t } = useTranslation()
  const labelOf = useDurationLabel()
  const isPreset = presets.includes(value)
  const [open, setOpen] = useState(false)
  const initial = splitMinutes(value)
  const [raw, setRaw] = useState(String(initial.n))
  const [unit, setUnit] = useState<DurationUnit>(initial.unit)
  const custom = open || !isPreset
  const problem = custom ? durationProblem(raw, unit, limits) : null
  const minutes = problem === null && custom ? Number(raw.replace(/[٠-٩]/g, (d) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)))) * UNIT_MINUTES[unit] : null

  const options = [...presets.map((m) => ({ key: String(m), label: labelOf(m) })), { key: 'custom', label: t('automation.sequence.custom') }]

  return (
    <div className="space-y-1.5" data-testid={testId}>
      <OptionChips label={label} testId={`${testId}-chips`} value={custom ? 'custom' : String(value)}
        onChange={(key) => {
          if (key === 'custom') { setOpen(true); return }
          setOpen(false)
          onCommit(Number(key))
        }}
        options={options} />
      {custom && (
        <div className="flex flex-wrap items-center gap-2" data-testid={`${testId}-custom`}>
          <input type="text" inputMode="numeric" dir="ltr" value={raw} aria-label={label} aria-invalid={problem !== null} data-testid={`${testId}-number`}
            onChange={(e) => setRaw(e.target.value)}
            onKeyDown={(e) => { if (e.key === 'Enter' && minutes !== null) onCommit(minutes) }}
            className={cn('field h-9 w-20 text-center tabular-nums', problem && 'border-[var(--color-status-lost)]')} />
          <OptionChips label={t('automation.sequence.unit')} testId={`${testId}-unit`} value={unit} onChange={(key) => setUnit(key as DurationUnit)}
            options={(['min', 'hour', 'day'] as const).map((u) => ({ key: u, label: t(`automation.sequence.unitName.${u}`) }))} />
          <button type="button" disabled={minutes === null || busy || minutes === value} aria-label={t('automation.sequence.apply')} title={t('automation.sequence.apply')}
            onClick={() => minutes !== null && onCommit(minutes)} data-testid={`${testId}-apply`}
            className="pressable grid size-9 place-items-center rounded-full bg-[var(--brand)] text-[var(--brand-ink)] disabled:opacity-40">
            <Check className="size-4" aria-hidden />
          </button>
          {problem && (
            <span role="alert" data-testid={`${testId}-problem`} className="flex items-center gap-1 text-[0.8125rem] font-medium text-[var(--color-status-lost)]">
              <AlertCircle className="size-4 shrink-0" aria-hidden />
              {t(`automation.sequence.problem.${problem}`, { min: labelOf(limits[0]), max: labelOf(limits[1]) })}
            </span>
          )}
        </div>
      )}
    </div>
  )
}
