import { useState } from 'react'
import { Search } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'
import { INPUT } from './FormFields'

/**
 * A choice on a public form, drawn open in the page: every option a chip you tap, nothing opens and nothing floats. It
 * reads the form's own design variables (`--f-*`), so a manager's colours reach it. A long list (seven or more) gets a
 * filter box; a very long one (country codes) shows the current choice and the first few until someone types, so the
 * form never becomes a wall of chips.
 */
export interface FormOption { key: string; label: string; hint?: string }

const SEARCH_FROM = 7
const WALL = 24
const PRESET = 10

function plain(text: string): string {
  return text.toLowerCase().replace(/[\u064B-\u065F\u0670\u0640]/g, '').trim()
}

export function FormSelectPanel({ options, value, onPick, testId, label, id }: {
  options: FormOption[]
  value: string
  onPick: (key: string) => void
  testId?: string
  label?: string
  id?: string
}) {
  const { t } = useTranslation()
  const [query, setQuery] = useState('')
  const searchable = options.length >= SEARCH_FROM

  const q = plain(query)
  const matches = q ? options.filter((o) => plain(`${o.label} ${o.hint ?? ''} ${o.key}`).includes(q)) : options
  const wall = !q && options.length > WALL
  const current = options.find((o) => o.key === value)
  const shown = wall
    ? [...(current ? [current] : []), ...options.filter((o) => o.key !== value).slice(0, PRESET)]
    : matches.slice(0, q ? WALL : options.length)

  return (
    <div className="space-y-1.5" id={id} data-testid={testId}>
      {searchable && (
        <div className="relative">
          <Search aria-hidden className="pointer-events-none absolute start-2.5 top-1/2 size-4 -translate-y-1/2 text-[var(--f-muted)]" />
          <input
            value={query}
            aria-label={t('picker.search')}
            placeholder={t('picker.search')}
            data-testid={testId ? `${testId}-search` : undefined}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Escape') { e.stopPropagation(); setQuery('') }
              if (e.key === 'Enter') { e.preventDefault(); if (matches[0]) { onPick(matches[0].key); setQuery('') } }
            }}
            className={cn(INPUT, 'h-11 ps-8')}
          />
        </div>
      )}
      <div role="radiogroup" aria-label={label} className="flex flex-wrap gap-1.5">
        {shown.length === 0 && <p className="px-1 py-1 text-[0.875rem] text-[var(--f-muted)]">{t('picker.none')}</p>}
        {shown.map((o) => (
          <button
            key={o.key}
            type="button"
            role="radio"
            aria-checked={o.key === value}
            title={o.hint ? `${o.label} ${o.hint}` : o.label}
            data-testid={testId ? `${testId}-option-${o.key}` : undefined}
            onClick={() => { onPick(o.key); setQuery('') }}
            className={cn(
              'flex min-h-11 max-w-full items-center gap-1.5 rounded-full border px-3.5 text-[0.9375rem]',
              o.key === value
                ? 'border-[var(--f-primary)] bg-[color-mix(in_srgb,var(--f-primary)_12%,white)] font-semibold text-[var(--f-ink)]'
                : 'border-[var(--f-border)] bg-white text-[var(--f-ink)] hover:bg-[color-mix(in_srgb,var(--f-primary)_8%,white)]',
            )}
          >
            <span className="min-w-0 truncate">{o.label}</span>
            {o.hint && <span dir="ltr" className="shrink-0 text-[0.8125rem] text-[var(--f-muted)]">{o.hint}</span>}
          </button>
        ))}
      </div>
      {wall && <p className="px-1 text-[0.8125rem] text-[var(--f-muted)]">{t('picker.search')}…</p>}
    </div>
  )
}

/** The whole choice, for a field that stands alone: the chips, drawn open. */
export function FormSelect({ id, testId, value, options, onChange, label }: {
  id?: string
  testId?: string
  value: string
  options: FormOption[]
  onChange: (key: string) => void
  placeholder?: string
  disabled?: boolean
  onFocus?: () => void
  invalid?: boolean
  describedBy?: string
  required?: boolean
  label?: string
}) {
  return (
    <div className="min-w-0">
      <FormSelectPanel id={id} options={options} value={value} testId={testId} label={label} onPick={onChange} />
    </div>
  )
}
