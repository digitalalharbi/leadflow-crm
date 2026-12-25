import { useId, useMemo, useState } from 'react'
import { Search } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'

export interface PickerOption {
  key: string
  label: string
  /** The group it sits under (a purpose, a template). Groups keep their first-seen order. */
  group?: string
  disabled?: boolean
}

/**
 * A choice among many, drawn open in the page: every option is a chip you tap, grouped under small headings when the
 * options have groups. Nothing opens and nothing floats, so a modal's scroll area can never clip it and a thumb never
 * has to find a list. A long set (more than eight) gets a filter box above the chips; the filter matches the label as
 * typed, ignoring case and Arabic diacritics, Enter takes the first match and Escape clears it.
 *
 * Test ids: the group is `<testid>`, each option `<testid>-option-<key>`, the filter `<testid>-search`.
 */
const FILTER_FROM = 8

export function OptionPicker({ label, value, options, onChange, placeholder, testId, className, disabled }: {
  label?: string
  value: string
  options: PickerOption[]
  onChange: (key: string) => void
  placeholder?: string
  testId?: string
  className?: string
  disabled?: boolean
}) {
  const { t } = useTranslation()
  const [query, setQuery] = useState('')
  const labelId = useId()

  const shown = useMemo(() => {
    const q = normalise(query)
    return q ? options.filter((o) => normalise(o.label).includes(q)) : options
  }, [options, query])

  const groups = useMemo(() => {
    const order: string[] = []
    const byGroup = new Map<string, PickerOption[]>()
    for (const o of shown) {
      const g = o.group ?? ''
      if (!byGroup.has(g)) { byGroup.set(g, []); order.push(g) }
      byGroup.get(g)!.push(o)
    }
    return order.map((g) => ({ group: g, items: byGroup.get(g)! }))
  }, [shown])

  const filterable = options.length > FILTER_FROM

  return (
    <div className={cn('min-w-0', className)} data-testid={testId}>
      {label && <span id={labelId} className="mb-1.5 block text-[0.9375rem] font-semibold text-[var(--color-ink)]">{label}</span>}
      {filterable && (
        <div className="relative mb-1.5">
          <Search aria-hidden className="pointer-events-none absolute start-2.5 top-1/2 size-4 -translate-y-1/2 text-[var(--color-ink-subtle)]" />
          <input
            value={query}
            disabled={disabled}
            data-testid={testId ? `${testId}-search` : undefined}
            aria-label={t('picker.search')}
            placeholder={t('picker.search')}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Escape') { e.stopPropagation(); setQuery('') }
              if (e.key === 'Enter') { e.preventDefault(); const first = shown.find((o) => !o.disabled); if (first) { onChange(first.key); setQuery('') } }
            }}
            className="field w-full ps-8"
          />
        </div>
      )}
      <div role="radiogroup" aria-labelledby={label ? labelId : undefined} aria-label={label ? undefined : placeholder} className="space-y-1.5">
        {options.length === 0 && <p className="text-[0.875rem] text-[var(--color-ink-subtle)]">{placeholder ?? '—'}</p>}
        {options.length > 0 && shown.length === 0 && <p className="text-[0.875rem] text-[var(--color-ink-subtle)]">{t('picker.none')}</p>}
        {groups.map(({ group, items }) => (
          <div key={group || 'all'} role="group" aria-label={group || undefined} className="space-y-1">
            {group && <p className="text-[0.75rem] font-semibold text-[var(--color-ink-subtle)]">{group}</p>}
            <div className="flex min-w-0 flex-wrap gap-1">
              {items.map((o) => (
                <button
                  key={o.key}
                  type="button"
                  role="radio"
                  aria-checked={o.key === value}
                  disabled={disabled || o.disabled}
                  title={o.label}
                  data-testid={testId ? `${testId}-option-${o.key}` : undefined}
                  onClick={() => { onChange(o.key); setQuery('') }}
                  className={cn(
                    'pressable min-h-7 min-w-0 max-w-full truncate rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium disabled:opacity-50',
                    o.key === value ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
                  )}
                >
                  {o.label}
                </button>
              ))}
            </div>
          </div>
        ))}
      </div>
    </div>
  )
}

/** Case and Arabic diacritics (tashkeel, tatweel) never decide whether a name matches. */
function normalise(text: string): string {
  return text.toLowerCase().replace(/[\u064B-\u065F\u0670\u0640]/g, '').trim()
}
