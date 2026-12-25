import { Children, Fragment, isValidElement, type ChangeEvent, type ReactElement, type ReactNode } from 'react'
import { OptionChips } from '@/components/boards/FilterChips'
import { OptionPicker, type PickerOption } from './OptionPicker'
import { cn } from '@/lib/cn'

/**
 * The same call shape as `<Select>` (label, value, `onChange(e)` with `e.target.value`, `<option>`
 * children) rendered as a choice, never a native list: a few short options become chips, a longer
 * or wordier set becomes the searchable OptionPicker. One place decides, so a screen never picks
 * between the two by hand.
 *
 * `inline` forces chips whatever the count (they wrap, long names are clipped with the full name on hover): for screens where the person should see every choice at once, never open a list.
 *
 * Test ids: chips are `<testid>-<key>`, the open picker is `<testid>-option-<key>` (with `<testid>-search` for a long set).
 */
const CHIP_MAX_OPTIONS = 5
const CHIP_MAX_LABEL = 18

function collect(children: ReactNode, group?: string, out: PickerOption[] = []): PickerOption[] {
  Children.forEach(children, (child) => {
    if (!isValidElement(child)) return
    const el = child as ReactElement<{ value?: string | number; children?: ReactNode; label?: string; disabled?: boolean }>
    if (el.type === Fragment) { collect(el.props.children, group, out); return }
    if (el.type === 'optgroup') { collect(el.props.children, el.props.label, out); return }
    if (el.type === 'option') {
      const text = Children.toArray(el.props.children).join('')
      out.push({ key: String(el.props.value ?? text), label: text, group, disabled: el.props.disabled })
    }
  })
  return out
}

export function ChoiceSelect({ label, value, onChange, children, className, containerClassName, disabled, required, hint, error, inline, 'aria-label': ariaLabel, 'data-testid': testId }: {
  label?: string
  value: string | number | readonly string[] | undefined
  onChange?: (e: ChangeEvent<HTMLSelectElement>) => void
  children?: ReactNode
  className?: string
  containerClassName?: string
  disabled?: boolean
  required?: boolean
  hint?: string
  error?: string
  inline?: boolean
  'aria-label'?: string
  'data-testid'?: string
}) {
  const all = collect(children)
  const current = String(value ?? '')
  const report = (key: string) => onChange?.({ target: { value: key }, currentTarget: { value: key } } as unknown as ChangeEvent<HTMLSelectElement>)
  const name = label ?? ariaLabel ?? ''
  const usable = all.filter((o) => !(o.disabled && o.key === ''))
  const chips = inline ? !usable.some((o) => o.group) : usable.length <= CHIP_MAX_OPTIONS && usable.every((o) => o.label.length <= CHIP_MAX_LABEL && !o.group)

  return (
    <div className={cn('min-w-0', containerClassName, className?.includes('flex-1') && 'flex-1')}>
      {chips ? (
        <>
          {label && (
            <span className="mb-1.5 flex flex-wrap items-baseline gap-x-2 text-[0.9375rem] font-semibold text-[var(--color-ink)]">
              {label}{required && <span aria-hidden className="text-[var(--color-status-lost)]">*</span>}
              {hint && <span className="text-[0.875rem] font-normal text-[var(--color-ink-subtle)]">{hint}</span>}
            </span>
          )}
          <fieldset disabled={disabled} className="m-0 min-w-0 border-0 p-0 disabled:opacity-60">
            <OptionChips label={name} options={usable.map((o) => ({ key: o.key, label: o.label }))} value={current} onChange={report} testId={testId} />
          </fieldset>
        </>
      ) : (
        <OptionPicker
          label={label}
          value={current}
          options={usable}
          onChange={report}
          placeholder={ariaLabel}
          testId={testId}
          disabled={disabled}
        />
      )}
      {error && <p role="alert" className="mt-1.5 text-[0.875rem] font-medium text-[var(--color-status-lost)]">{error}</p>}
    </div>
  )
}
