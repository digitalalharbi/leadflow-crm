import { useEffect, useRef, useState, type ReactNode } from 'react'
import { Check, ChevronDown, Search } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'
import { INPUT } from './FormFields'

/**
 * A choice on a public form without the native list: a field that shows the current choice and opens a
 * panel of buttons, with a search box once the list is long. It reads the form's own design variables
 * (`--f-*`), so a manager's colours reach it, and the panel opens in the flow rather than floating, so
 * no card around the form can clip it.
 */
export interface FormOption { key: string; label: string; hint?: string }

const SEARCH_FROM = 7

function plain(text: string): string {
  return text.toLowerCase().replace(/[\u064B-\u065F\u0670\u0640]/g, '').trim()
}

export function FormSelectTrigger({ id, testId, open, onToggle, disabled, onFocus, invalid, describedBy, required, label, className, children }: {
  id?: string
  testId?: string
  open: boolean
  onToggle: () => void
  disabled?: boolean
  onFocus?: () => void
  invalid?: boolean
  describedBy?: string
  required?: boolean
  label?: string
  className?: string
  children: ReactNode
}) {
  return (
    <button
      type="button"
      id={id}
      data-testid={testId}
      disabled={disabled}
      aria-haspopup="listbox"
      aria-expanded={open}
      aria-label={label}
      aria-invalid={invalid ? true : undefined}
      aria-required={required || undefined}
      aria-describedby={describedBy}
      onFocus={onFocus}
      onClick={onToggle}
      className={cn(INPUT, 'flex cursor-pointer items-center justify-between gap-2 text-start disabled:cursor-not-allowed disabled:opacity-60', className)}
    >
      {children}
      <ChevronDown aria-hidden className={cn('size-4 shrink-0 text-[var(--f-muted)] transition-transform', open && 'rotate-180')} />
    </button>
  )
}

export function FormSelectPanel({ options, value, onPick, onClose, testId, label }: {
  options: FormOption[]
  value: string
  onPick: (key: string) => void
  onClose: () => void
  testId?: string
  label?: string
}) {
  const { t } = useTranslation()
  const [query, setQuery] = useState('')
  const search = useRef<HTMLInputElement>(null)
  const searchable = options.length >= SEARCH_FROM

  useEffect(() => { search.current?.focus() }, [])

  const q = plain(query)
  const shown = q ? options.filter((o) => plain(`${o.label} ${o.hint ?? ''} ${o.key}`).includes(q)) : options

  return (
    <div className="mt-1 rounded-[var(--f-radius)] border border-[var(--f-border)] bg-white p-1.5 shadow-sm" data-testid={testId ? `${testId}-panel` : undefined}>
      {searchable && (
        <div className="relative mb-1">
          <Search aria-hidden className="pointer-events-none absolute start-2.5 top-1/2 size-4 -translate-y-1/2 text-[var(--f-muted)]" />
          <input
            ref={search}
            value={query}
            aria-label={t('picker.search')}
            placeholder={t('picker.search')}
            data-testid={testId ? `${testId}-search` : undefined}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Escape') { e.stopPropagation(); onClose() }
              if (e.key === 'Enter') { e.preventDefault(); if (shown[0]) onPick(shown[0].key) }
            }}
            className={cn(INPUT, 'h-11 ps-8')}
          />
        </div>
      )}
      <div role="listbox" aria-label={label} className="max-h-56 overflow-y-auto" onKeyDown={(e) => { if (e.key === 'Escape') onClose() }}>
        {shown.length === 0 && <p className="px-2 py-2 text-[0.875rem] text-[var(--f-muted)]">{t('picker.none')}</p>}
        {shown.map((o) => (
          <button
            key={o.key}
            type="button"
            role="option"
            aria-selected={o.key === value}
            title={o.label}
            data-testid={testId ? `${testId}-option-${o.key}` : undefined}
            onClick={() => onPick(o.key)}
            className={cn(
              'flex min-h-11 w-full items-center justify-between gap-2 rounded-lg px-3 text-start text-[0.9375rem]',
              o.key === value ? 'bg-[color-mix(in_srgb,var(--f-primary)_12%,white)] font-semibold text-[var(--f-ink)]' : 'text-[var(--f-ink)] hover:bg-[color-mix(in_srgb,var(--f-primary)_8%,white)]',
            )}
          >
            <span className="min-w-0 truncate">{o.label}</span>
            {o.hint && <span dir="ltr" className="shrink-0 text-[0.8125rem] text-[var(--f-muted)]">{o.hint}</span>}
            {o.key === value && <Check aria-hidden className="size-4 shrink-0" />}
          </button>
        ))}
      </div>
    </div>
  )
}

/** The whole choice: the field and its panel, for a field that stands alone. */
export function FormSelect({ id, testId, value, options, onChange, placeholder, disabled, onFocus, invalid, describedBy, required, label }: {
  id?: string
  testId?: string
  value: string
  options: FormOption[]
  onChange: (key: string) => void
  placeholder: string
  disabled?: boolean
  onFocus?: () => void
  invalid?: boolean
  describedBy?: string
  required?: boolean
  label?: string
}) {
  const [open, setOpen] = useState(false)
  const current = options.find((o) => o.key === value)

  return (
    <div className="min-w-0">
      <FormSelectTrigger id={id} testId={testId} open={open} onToggle={() => setOpen((v) => !v)} disabled={disabled} onFocus={onFocus} invalid={invalid} describedBy={describedBy} required={required} label={label}>
        <span className={cn('min-w-0 truncate', !current && 'text-[#6B7A76]')} title={current?.label}>{current?.label ?? placeholder}</span>
      </FormSelectTrigger>
      {open && <FormSelectPanel options={options} value={value} testId={testId} label={label} onClose={() => setOpen(false)} onPick={(key) => { onChange(key); setOpen(false) }} />}
    </div>
  )
}
