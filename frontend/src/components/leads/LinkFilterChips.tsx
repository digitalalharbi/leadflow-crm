import { X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import type { LeadFilters } from '@/features/leads'

type Chip = { key: string; label: string; clear: Partial<LeadFilters> }

/**
 * What a link filtered the list by, said once as small chips with a remove button: the funnel step, the branch of the
 * hierarchy, a stalled list, a qualification, a lost reason or a campaign name. Without it a person opens a number and
 * cannot tell what cut the list. No list to pick from: each chip is only removable.
 */
export function LinkFilterChips({ filters, onChange }: { filters: LeadFilters; onChange: (next: Partial<LeadFilters>) => void }) {
  const { t } = useTranslation()
  const chips: Chip[] = []

  if (filters.funnel) chips.push({ key: 'funnel', label: t(`linkFilter.funnel.${filters.funnel}`, { defaultValue: filters.funnel }), clear: { funnel: undefined, page: 1 } })

  for (const [level, id] of Object.entries(filters.hier ?? {})) {
    const value = id === 'none' ? t('linkFilter.none') : level === 'source' ? t(`platforms.${id}`, { defaultValue: id }) : id
    chips.push({
      key: `hier.${level}`,
      label: `${t(`linkFilter.level.${level}`, { defaultValue: level })}: ${value}`,
      clear: { hier: Object.fromEntries(Object.entries(filters.hier ?? {}).filter(([k]) => k !== level)) as Record<string, string>, page: 1 },
    })
  }

  if (filters.stalled) chips.push({ key: 'stalled', label: t('linkFilter.stalled'), clear: { stalled: undefined, page: 1 } })
  if (filters.qualification_status?.length) chips.push({ key: 'qualification_status', label: filters.qualification_status.map((s) => t(`linkFilter.qualification.${s}`, { defaultValue: s })).join('، '), clear: { qualification_status: undefined, page: 1 } })
  if (filters.lost_reason?.length) chips.push({ key: 'lost_reason', label: t('linkFilter.lostReason', { reason: filters.lost_reason.join('، ') }), clear: { lost_reason: undefined, page: 1 } })
  if (filters.campaign_name) chips.push({ key: 'campaign_name', label: t('linkFilter.campaign', { name: filters.campaign_name }), clear: { campaign_name: undefined, page: 1 } })

  if (chips.length === 0) return null

  return (
    <div className="mb-2 flex flex-wrap items-center gap-1.5" data-testid="link-filter-chips">
      {chips.map((c) => (
        <span key={c.key} className="inline-flex max-w-full items-center gap-1 rounded-full bg-[var(--brand-soft)] ps-2.5 pe-1 py-0.5 text-[0.875rem]" data-testid="link-filter-chip" data-chip={c.key}>
          <span className="truncate" dir="auto" title={c.label}>{c.label}</span>
          <button type="button" onClick={() => onChange(c.clear)} aria-label={t('common.clearFilters')} title={t('common.clearFilters')}
            className="grid size-6 shrink-0 place-items-center rounded-full hover:bg-[var(--color-surface)]">
            <X className="size-3.5" aria-hidden />
          </button>
        </span>
      ))}
    </div>
  )
}
