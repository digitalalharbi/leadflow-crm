import { useEffect, useState, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button } from './Button'
import { cn } from '@/lib/cn'

export interface SheetStep { key: string; title: string; body: ReactNode }

/**
 * A compact dialog that does not scroll: what a change needs is split into named steps (next, back, done) so each one
 * fits the screen, instead of one tall form inside a scrolling box. On a phone it rises from the bottom edge; on a
 * desktop it sits in the centre. One step is a plain sheet; several get a row of dots and the next/back buttons.
 */
export function Sheet({ open, onClose, title, steps, onDone, doneLabel, busy = false, canAdvance = true, testId = 'sheet', index: controlled, onIndexChange, wide = false, footerExtra, hideDone = false, dots = true }: {
  open: boolean
  onClose: () => void
  title: string
  steps: SheetStep[]
  onDone: () => void
  doneLabel?: string
  busy?: boolean
  /** False keeps "next" off until the current step is complete. */
  canAdvance?: boolean
  testId?: string
  /** A step the caller already tracks (a rail, a jump link): pass it and the change handler and the sheet follows. */
  index?: number
  onIndexChange?: (index: number) => void
  /** A form with grids needs more than a phone-sized column on a desktop. */
  wide?: boolean
  /** Always at the foot, on every step (a save that does not wait for the last step). */
  footerExtra?: ReactNode
  /** The last step ends with `footerExtra` instead of a done button. */
  hideDone?: boolean
  dots?: boolean
}) {
  const { t } = useTranslation()
  const [inner, setInner] = useState(0)
  const index = controlled ?? inner
  const setIndex = (i: number) => { setInner(i); onIndexChange?.(i) }

  useEffect(() => { if (open) setInner(0) }, [open])
  useEffect(() => {
    if (!open) return
    const onKey = (event: KeyboardEvent) => { if (event.key === 'Escape') onClose() }
    document.addEventListener('keydown', onKey)
    return () => document.removeEventListener('keydown', onKey)
  }, [open, onClose])

  if (!open || steps.length === 0) return null
  const step = steps[Math.min(index, steps.length - 1)]
  const last = index >= steps.length - 1

  return createPortal(
    <div className="fixed inset-0 z-50 flex items-end justify-center sm:items-center sm:p-4" data-testid={testId}>
      <button type="button" aria-label={t('common.close')} tabIndex={-1} className="absolute inset-0 animate-fade bg-[color-mix(in_srgb,var(--color-neutral-950)_45%,transparent)] backdrop-blur-[3px]" onClick={onClose} />
      <div role="dialog" aria-modal="true" aria-label={title} className={cn(wide ? 'max-w-2xl' : 'max-w-md', 'relative z-10 flex w-full animate-rise flex-col gap-3 overflow-hidden rounded-t-[var(--radius-panel)] bg-[var(--color-surface-raised)] p-4 pb-[max(1rem,env(safe-area-inset-bottom))] shadow-[var(--shadow-pop)] sm:rounded-[var(--radius-panel)]')}>
        <header className="flex min-w-0 items-center gap-2">
          <h2 className="min-w-0 flex-1 truncate text-[1.0625rem] font-semibold" title={`${title} — ${step.title}`}>{steps.length > 1 ? step.title : title}</h2>
          {steps.length > 1 && dots && (
            <span className="flex shrink-0 items-center gap-1" aria-hidden>
              {steps.map((s, i) => <span key={s.key} className={cn('h-1.5 rounded-full transition-all', i === index ? 'w-4 bg-[var(--brand)]' : 'w-1.5 bg-[var(--color-border-strong)]')} />)}
            </span>
          )}
          <button type="button" onClick={onClose} aria-label={t('common.close')} className="pressable grid size-8 shrink-0 place-items-center rounded-[var(--radius-control)] text-[var(--color-ink-muted)] hover:bg-[var(--color-surface-sunken)]">
            <X className="size-4" aria-hidden />
          </button>
        </header>
        <div className="min-w-0 max-h-[62dvh] overflow-y-auto" data-testid={`${testId}-step-${step.key}`}>{step.body}</div>
        <footer className="flex justify-end gap-2">
          {index > 0 ? <Button variant="ghost" size="sm" onClick={() => setIndex(index - 1)} data-testid={`${testId}-back`}>{t('common.back')}</Button> : <Button variant="ghost" size="sm" onClick={onClose}>{t('common.cancel')}</Button>}
          {footerExtra}
          {last && hideDone ? null : last
            ? <Button size="sm" loading={busy} onClick={onDone} disabled={!canAdvance} data-testid={`${testId}-done`}>{doneLabel ?? t('common.confirm')}</Button>
            : <Button size="sm" onClick={() => setIndex(index + 1)} disabled={!canAdvance} data-testid={`${testId}-next`}>{t('common.next')}</Button>}
        </footer>
      </div>
    </div>,
    document.body,
  )
}
