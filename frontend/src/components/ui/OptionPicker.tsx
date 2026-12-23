import { useEffect, useId, useMemo, useRef, useState } from 'react'
import { Check, ChevronDown, Search } from 'lucide-react'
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
 * A choice among many, without the native select: a field showing the current choice that opens
 * a panel with a search box and the options as buttons. The panel opens in the flow rather than
 * floating, so a modal's own scroll area can never clip it, and it works the same with a thumb.
 *
 * Search matches the label as typed, ignoring case and Arabic diacritics; Enter takes the first
 * match and Escape closes. The picked key is reported once and the panel closes.
 */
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
  const [open, setOpen] = useState(false)
  const [query, setQuery] = useState('')
  const root = useRef<HTMLDivElement>(null)
  const search = useRef<HTMLInputElement>(null)
  const labelId = useId()
  const listId = useId()

  const current = options.find((o) => o.key === value)

  useEffect(() => {
    if (!open) return
    search.current?.focus()
    const away = (e: MouseEvent) => { if (root.current && !root.current.contains(e.target as Node)) setOpen(false) }
    document.addEventListener('mousedown', away)
    return () => document.removeEventListener('mousedown', away)
  }, [open])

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

  const pick = (key: string) => {
    onChange(key)
    setOpen(false)
    setQuery('')
  }

  const searchable = options.length > 6

  return (
    <div ref={root} className={cn('min-w-0', className)} data-testid={testId}>
      {label && <span id={labelId} className="mb-1.5 block text-[0.9375rem] font-semibold text-[var(--color-ink)]">{label}</span>}
      <button
        type="button"
        disabled={disabled}
        aria-haspopup="listbox"
        aria-expanded={open}
        aria-labelledby={label ? labelId : undefined}
        aria-label={label ? undefined : placeholder}
        title={current?.label}
        data-testid={testId ? `${testId}-trigger` : undefined}
        onClick={() => setOpen((v) => !v)}
        className="field flex w-full cursor-pointer items-center justify-between gap-2 text-start"
      >
        <span className={cn('min-w-0 truncate', !current && 'text-[var(--color-ink-subtle)]')}>{current?.label ?? placeholder ?? '—'}</span>
        <ChevronDown aria-hidden className={cn('size-4 shrink-0 text-[var(--color-ink-subtle)] transition-transform', open && 'rotate-180')} />
      </button>

      {open && (
        <div className="mt-1 rounded-xl border border-[var(--color-line)] bg-[var(--color-surface)] p-1.5 shadow-sm">
          {searchable && (
            <div className="relative mb-1">
              <Search aria-hidden className="pointer-events-none absolute start-2.5 top-1/2 size-4 -translate-y-1/2 text-[var(--color-ink-subtle)]" />
              <input
                ref={search}
                value={query}
                data-testid={testId ? `${testId}-search` : undefined}
                aria-label={t('picker.search')}
                placeholder={t('picker.search')}
                onChange={(e) => setQuery(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key === 'Escape') { e.stopPropagation(); setOpen(false) }
                  if (e.key === 'Enter') { e.preventDefault(); const first = shown.find((o) => !o.disabled); if (first) pick(first.key) }
                }}
                className="field w-full ps-8"
              />
            </div>
          )}
          <div id={listId} role="listbox" aria-label={label} className="max-h-56 overflow-y-auto">
            {shown.length === 0 && <p className="px-2 py-2 text-[0.875rem] text-[var(--color-ink-subtle)]">{t('picker.none')}</p>}
            {groups.map(({ group, items }) => (
              <div key={group || 'all'} role="group" aria-label={group || undefined}>
                {group && <p className="px-2 pt-1.5 pb-0.5 text-[0.75rem] font-semibold text-[var(--color-ink-subtle)]">{group}</p>}
                {items.map((o) => (
                  <button
                    key={o.key}
                    type="button"
                    role="option"
                    aria-selected={o.key === value}
                    disabled={o.disabled}
                    title={o.label}
                    data-testid={testId ? `${testId}-option-${o.key}` : undefined}
                    onClick={() => pick(o.key)}
                    className={cn(
                      'pressable flex w-full items-center justify-between gap-2 rounded-lg px-2.5 py-1.5 text-start text-[0.9375rem] disabled:opacity-50',
                      o.key === value ? 'bg-[var(--color-chrome-fill)] font-semibold text-[var(--color-ink)]' : 'text-[var(--color-ink-muted)] hover:bg-[var(--color-chrome-fill)]',
                    )}
                  >
                    <span className="min-w-0 truncate">{o.label}</span>
                    {o.key === value && <Check aria-hidden className="size-4 shrink-0" />}
                  </button>
                ))}
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  )
}

/** Case and Arabic diacritics (tashkeel, tatweel) never decide whether a name matches. */
function normalise(text: string): string {
  return text.toLowerCase().replace(/[\u064B-\u065F\u0670\u0640]/g, '').trim()
}
