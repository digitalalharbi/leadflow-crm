import { useQuery } from '@tanstack/react-query'
import { RotateCcw, UserRound } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { fetchLeads } from '@/features/leads'
import { SAMPLE, type VariableValues } from '@/features/messaging'
import { cn } from '@/lib/cn'

/**
 * The values a library preview is filled with. Each variable the shown messages use is a small field, and every card
 * re-reads as it is typed. A real customer's name and city can stand in for the sample ones, in one tap.
 */
export function VariableBar({ names, values, onChange, onReset }: {
  names: string[]
  values: VariableValues
  onChange: (next: VariableValues) => void
  onReset: () => void
}) {
  const { t } = useTranslation()
  const leads = useQuery({ queryKey: ['library-preview-leads'], queryFn: () => fetchLeads({ per_page: 5 } as never), staleTime: 5 * 60_000 })

  const changed = names.some((name) => (values[name] ?? '') !== SAMPLE[name])
  const recent = leads.data?.data ?? []

  return (
    <div className="flex flex-wrap items-center gap-x-2 gap-y-1.5 rounded-[var(--radius-card)] bg-[var(--color-chrome-fill)] px-2.5 py-2" data-testid="variable-bar">
      {names.map((name) => (
        <label key={name} className="inline-flex min-w-0 items-center gap-1.5 rounded-full bg-[var(--color-surface)] py-0.5 ps-2.5 pe-1 text-[0.8125rem]">
          <span className="shrink-0 font-semibold text-[var(--brand-text)]">{t(`templates.variable.${name}`, { defaultValue: name })}</span>
          <input
            value={values[name] ?? ''}
            onChange={(event) => onChange({ ...values, [name]: event.target.value })}
            aria-label={t(`templates.variable.${name}`, { defaultValue: name })}
            data-testid={`variable-${name}`}
            size={Math.min(Math.max((values[name] ?? '').length, 4), 18)}
            className="min-w-0 rounded-full bg-transparent px-1.5 py-0.5 text-[var(--color-ink)] outline-none focus:bg-[var(--color-chrome-fill)]"
          />
        </label>
      ))}

      {recent.length > 0 && (
        <span className="inline-flex flex-wrap items-center gap-1" role="group" aria-label={t('templates.variable.fromLead')}>
          <UserRound className="size-3.5 text-[var(--color-ink-subtle)]" aria-hidden />
          {recent.map((lead) => (
            <button
              key={lead.id}
              type="button"
              title={lead.full_name}
              data-testid={`variable-lead-${lead.id}`}
              onClick={() => onChange({
                ...values,
                name: (lead.full_name ?? '').split(' ')[0] || values.name || '',
                ...(lead.city ? { city: lead.city } : {}),
                ...(lead.project?.name ? { project: lead.project.name } : {}),
              })}
              className={cn('pressable max-w-28 truncate rounded-full bg-[var(--color-surface)] px-2.5 py-0.5 text-[0.8125rem] text-[var(--color-ink-muted)] hover:text-[var(--color-ink)]')}
            >
              {lead.full_name}
            </button>
          ))}
        </span>
      )}

      {changed && (
        <button type="button" onClick={onReset} title={t('templates.variable.reset')} aria-label={t('templates.variable.reset')} data-testid="variable-reset" className="pressable ms-auto grid size-7 place-items-center rounded-full text-[var(--color-ink-muted)] hover:bg-[var(--color-surface)]">
          <RotateCcw className="size-4" aria-hidden />
        </button>
      )}
    </div>
  )
}
