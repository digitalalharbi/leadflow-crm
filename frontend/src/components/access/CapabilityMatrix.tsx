import { Check, Eye } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'

/**
 * What a role may do, as one board: a card per area of the product and, inside it, a chip per
 * action. A chip that is on is filled; the head shows how many of the area's actions are held and
 * one tap on it switches the whole area. The server holds the real table — this only edits or
 * reads it, so a chip the person may not change is drawn disabled, never hidden.
 */
export function CapabilityMatrix({
  resources, actions, grants, viewOnly = [], readOnly = false, baseGrants, onChange, testPrefix = 'grant', cellPrefix,
}: {
  resources: string[]
  actions: string[]
  grants: Record<string, string[]>
  /** Areas that can only be read: their other actions stay off. */
  viewOnly?: string[]
  readOnly?: boolean
  /** The built-in defaults: a chip that differs from them gets a ring. */
  baseGrants?: Record<string, string[]>
  onChange?: (resource: string, next: string[]) => void
  testPrefix?: string
  /** Adds `cell-<prefix>-<resource>` with the actions held, for the read-only view. */
  cellPrefix?: string
}) {
  const { t } = useTranslation()

  return (
    <ul className="grid grid-cols-[repeat(auto-fill,minmax(min(100%,16rem),1fr))] gap-2" data-testid="capability-matrix">
      {resources.map((resource) => {
        const held = grants[resource] ?? []
        const allowed = actions.filter((a) => !(viewOnly.includes(resource) && a !== 'view'))
        const allOn = allowed.length > 0 && allowed.every((a) => held.includes(a))
        const editable = !readOnly && !!onChange

        return (
          <li
            key={resource}
            data-testid={cellPrefix ? `cell-${cellPrefix}-${resource}` : undefined}
            data-actions={cellPrefix ? held.join(',') : undefined}
            className={cn('flex min-w-0 flex-col gap-2 rounded-xl border border-[var(--color-line)] bg-[var(--color-surface)] p-2.5', held.length === 0 && 'opacity-75')}
          >
            <div className="flex items-center gap-2">
              <span className="min-w-0 flex-1 truncate text-[0.9375rem] font-semibold" title={t(`roles.resource.${resource}`)}>{t(`roles.resource.${resource}`)}</span>
              <span className="tabular text-[0.8125rem] text-[var(--color-ink-subtle)]">{held.length === 0 ? '—' : `${held.length}/${allowed.length}`}</span>
              {editable && (
                <button
                  type="button"
                  data-testid={`${testPrefix}-all-${resource}`}
                  aria-pressed={allOn}
                  aria-label={t('permBoard.allOf', { area: t(`roles.resource.${resource}`) })}
                  title={t('permBoard.allOf', { area: t(`roles.resource.${resource}`) })}
                  onClick={() => onChange(resource, allOn ? [] : allowed)}
                  className={cn('pressable grid size-6 place-items-center rounded-full', allOn ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}
                >
                  <Check aria-hidden className="size-3.5" />
                </button>
              )}
            </div>
            <div className="flex flex-wrap gap-1">
              {actions.map((action) => {
                const off = !allowed.includes(action)
                const on = held.includes(action)
                const changed = baseGrants !== undefined && on !== (baseGrants[resource]?.includes(action) ?? false)
                const label = t(`roles.action.${action}`)

                return (
                  <button
                    key={action}
                    type="button"
                    role="checkbox"
                    aria-checked={on}
                    aria-label={`${t(`roles.resource.${resource}`)}: ${label}`}
                    title={label}
                    disabled={off || !editable}
                    data-testid={`${testPrefix}-${resource}-${action}`}
                    onClick={() => onChange?.(resource, on ? held.filter((a) => a !== action) : [...held, action])}
                    className={cn(
                      'pressable inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium disabled:cursor-default',
                      on ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
                      off && !on && 'opacity-40',
                      changed && 'outline outline-2 outline-offset-1 outline-[var(--brand)]',
                    )}
                  >
                    {action === 'view' && <Eye aria-hidden className="size-3.5" />}
                    {label}
                  </button>
                )
              })}
            </div>
          </li>
        )
      })}
    </ul>
  )
}
