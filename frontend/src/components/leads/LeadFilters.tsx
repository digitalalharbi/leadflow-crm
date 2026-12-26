import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Filter, Search, X } from 'lucide-react'
import { Button, Input } from '@/components/ui'
import { FilterChips } from '@/components/boards/FilterChips'
import { platformColor } from '@/components/charts'
import { DateRangeBar } from '@/components/ui/DateRangeBar'
import { cn } from '@/lib/cn'
import { fetchLeadCustomFields, fetchLeadTags, type LeadFilters as Filters } from '@/features/leads'
import type { Project, Ref } from '@/types/api'

const STATUSES = ['new', 'contacted', 'qualified', 'appointment', 'won', 'lost'] as const
const TEMPERATURES = ['hot', 'warm', 'cold'] as const
const PLATFORMS = ['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin', 'website', 'webhook', 'manual'] as const
const FOLLOW_UPS = ['today', 'overdue', 'upcoming'] as const

/** Each select is single-value; the API accepts arrays. */
function single(value: string): string[] | undefined {
  return value ? [value] : undefined
}

/**
 * Search, then chips, then the controls behind a toggle.
 *
 * A row of seven always-open dropdowns is the default admin-template answer and
 * it costs the list a third of its vertical space before anyone has filtered
 * anything. What matters at rest is *what is currently filtered* — so that is
 * what stays visible, as removable chips, and the controls fold away.
 */
export function LeadFiltersBar({
  filters,
  onChange,
  onReset,
  projects,
  users,
  showAssignee,
  search,
  onSearchChange,
}: {
  filters: Filters
  onChange: (next: Partial<Filters>) => void
  onReset: () => void
  projects: Project[]
  users: Ref[]
  showAssignee: boolean
  search: string
  onSearchChange: (value: string) => void
}) {
  const { t } = useTranslation()
  const [open, setOpen] = useState(false)
  const customFields = useQuery({ queryKey: ['lead-custom-fields'], queryFn: fetchLeadCustomFields, staleTime: 5 * 60_000 })
  // Only the kinds that are a choice today: a pick from the field's options, or yes/no.
  const choiceFields = (customFields.data?.fields ?? []).filter((f) => f.type === 'select' || f.type === 'boolean')
  const setAnswer = (key: string, value: string) => {
    const next = { ...filters.cf }
    if (value) next[key] = [value]
    else delete next[key]
    onChange({ cf: Object.keys(next).length > 0 ? next : undefined })
  }
  const answerOf = (key: string) => {
    const v = filters.cf?.[key]
    return Array.isArray(v) ? (v[0] ?? '') : typeof v === 'string' ? v : ''
  }
  const tagsInUse = useQuery({ queryKey: ['lead-tags'], queryFn: fetchLeadTags, enabled: open, staleTime: 60_000 })

  // Each active filter, with the way to remove just that one.
  const chips: Array<{ key: string; label: string; clear: () => void }> = []

  if (filters.status?.[0]) {
    chips.push({
      key: 'status',
      label: t(`status.${filters.status[0]}`),
      clear: () => onChange({ status: undefined }),
    })
  }

  if (filters.temperature?.[0]) {
    chips.push({
      key: 'temperature',
      label: t(`temperature.${filters.temperature[0]}`),
      clear: () => onChange({ temperature: undefined }),
    })
  }

  if (filters.platform?.[0]) {
    chips.push({
      key: 'platform',
      label: t(`platforms.${filters.platform[0]}`, { defaultValue: filters.platform[0] }),
      clear: () => onChange({ platform: undefined }),
    })
  }

  if (filters.project_id) {
    chips.push({
      key: 'project',
      label: projects.find((p) => p.id === filters.project_id)?.name ?? t('leads.project'),
      clear: () => onChange({ project_id: undefined }),
    })
  }

  if (filters.assigned_to) {
    chips.push({
      key: 'assignee',
      label: users.find((u) => u.id === filters.assigned_to)?.name ?? t('leads.assignedTo'),
      clear: () => onChange({ assigned_to: undefined }),
    })
  }

  if (filters.follow_up) {
    chips.push({
      key: 'follow_up',
      label: t(`followUps.${filters.follow_up}`),
      clear: () => onChange({ follow_up: undefined }),
    })
  }

  if (filters.tag) {
    chips.push({
      key: 'tag',
      label: `${t('tags.filter')}: ${filters.tag}`,
      clear: () => onChange({ tag: undefined }),
    })
  }

  for (const field of choiceFields) {
    const answer = answerOf(field.key)
    if (!answer) continue
    chips.push({
      key: `cf-${field.key}`,
      label: `${field.label}: ${field.type === 'boolean' ? t(answer === '1' ? 'common.yes' : 'common.no') : answer}`,
      clear: () => setAnswer(field.key, ''),
    })
  }

  if (filters.campaign_name) {
    chips.push({
      key: 'campaign',
      label: filters.campaign_name,
      clear: () => onChange({ campaign_name: undefined }),
    })
  }

  if (filters.priority) {
    chips.push({
      key: 'priority',
      label: t('temperature.priority'),
      clear: () => onChange({ priority: undefined }),
    })
  }

  if (filters.wrong_fit) {
    chips.push({
      key: 'wrong_fit',
      label: t('pq.wrongFit'),
      clear: () => onChange({ wrong_fit: undefined }),
    })
  }

  if (filters.awaiting_contact) {
    chips.push({
      key: 'awaiting',
      label: t('dashboard.awaitingContact'),
      clear: () => onChange({ awaiting_contact: undefined }),
    })
  }

  if (filters.contact === 'unattempted') {
    chips.push({
      key: 'contact',
      label: t('dashboard.awaitingContact'),
      clear: () => onChange({ contact: undefined }),
    })
  }

  if (filters.replied) {
    chips.push({
      key: 'replied',
      label: t('campaignQuality.replied'),
      clear: () => onChange({ replied: undefined }),
    })
  }

  const hasAny = chips.length > 0 || Boolean(search)

  return (
    <div className="border-b border-[var(--color-line)]">
      <div className="flex flex-wrap items-center gap-2 p-3">
        <div className="relative w-full min-w-0 sm:w-auto sm:max-w-sm sm:flex-1">
          <Search
            className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-[var(--color-ink-subtle)]"
            aria-hidden
          />
          <Input
            value={search}
            onChange={(e) => onSearchChange(e.target.value)}
            placeholder={t('leads.searchPlaceholder')}
            className="ps-9"
            aria-label={t('common.search')}
            data-testid="lead-search"
          />
        </div>

        <Button
          variant={open ? 'secondary' : 'outline'}
          size="md"
          onClick={() => setOpen((v) => !v)}
          aria-expanded={open}
          data-testid="toggle-filters"
        >
          <Filter className="size-4" />
          {t('common.filter')}
          {chips.length > 0 && (
            <span className="tabular ms-0.5 rounded-full bg-[var(--brand)] px-1.5 text-[0.8125rem] text-[var(--brand-contrast)]">
              {chips.length}
            </span>
          )}
        </Button>

        {hasAny && (
          <Button variant="ghost" size="md" onClick={onReset} data-testid="clear-filters">
            {t('common.clearFilters')}
          </Button>
        )}
      </div>

      {/* What is currently filtered, always visible, each removable on its own. */}
      {chips.length > 0 && (
        <ul className="flex flex-wrap items-center gap-1.5 px-3 pb-3" data-testid="filter-chips">
          {chips.map((chip) => (
            <li key={chip.key}>
              <button
                type="button"
                onClick={chip.clear}
                className={cn(
                  'inline-flex items-center gap-1.5 rounded-full py-1 ps-2.5 pe-1.5',
                  'bg-[var(--brand-soft)] text-[0.875rem] font-medium text-[var(--brand)]',
                  'transition-colors hover:bg-[color-mix(in_srgb,var(--brand)_18%,transparent)]',
                )}
                data-testid={`chip-${chip.key}`}
              >
                {chip.label}
                <X className="size-3" aria-hidden />
                <span className="sr-only">{t('common.clearFilters')}</span>
              </button>
            </li>
          ))}
        </ul>
      )}

      {open && (
        <div
          className="grid gap-2 border-t border-[var(--color-line)] bg-[var(--color-surface-muted)] p-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4"
          data-testid="filter-controls"
        >
          <FilterChips
            className="col-span-full"
            label={t('leads.status')}
            allLabel={t('common.all')}
            testId="filter-status"
            value={filters.status?.[0] ?? ''}
            onChange={(v) => onChange({ status: single(v) })}
            options={STATUSES.map((k) => ({ key: k, label: t(`status.${k}`) }))}
          />
          <FilterChips
            className="col-span-full"
            label={t('leads.temperature')}
            allLabel={t('common.all')}
            testId="filter-temperature"
            value={filters.temperature?.[0] ?? ''}
            onChange={(v) => onChange({ temperature: single(v) })}
            options={TEMPERATURES.map((k) => ({ key: k, label: t(`temperature.${k}`) }))}
          />
          <FilterChips
            className="col-span-full"
            label={t('leads.platform')}
            allLabel={t('common.all')}
            testId="filter-platform"
            value={filters.platform?.[0] ?? ''}
            onChange={(v) => onChange({ platform: single(v) })}
            options={PLATFORMS.map((k) => ({ key: k, label: t(`platforms.${k}`, { defaultValue: k }), color: platformColor(k) }))}
          />
          <FilterChips
            className="col-span-full"
            label={t('leads.project')}
            allLabel={t('common.all')}
            testId="filter-project"
            value={filters.project_id ?? ''}
            onChange={(v) => onChange({ project_id: v || undefined })}
            options={projects.map((p) => ({ key: p.id, label: p.name }))}
          />
          {showAssignee && (
            <FilterChips
              className="col-span-full"
              label={t('leads.assignedTo')}
              allLabel={t('common.all')}
              testId="filter-assignee"
              value={filters.assigned_to ?? ''}
              onChange={(v) => onChange({ assigned_to: v || undefined })}
              options={users.map((u) => ({ key: u.id, label: u.name }))}
            />
          )}
          <FilterChips
            className="col-span-full"
            label={t('tags.filter')}
            allLabel={t('tags.any')}
            testId="filter-tag"
            value={filters.tag ?? ''}
            onChange={(v) => onChange({ tag: v || undefined })}
            options={(tagsInUse.data?.tags ?? []).map(({ tag, count }) => ({ key: tag, label: `${tag} (${count})` }))}
          />
          <FilterChips
            className="col-span-full"
            label={t('leads.nextFollowUp')}
            allLabel={t('common.all')}
            testId="filter-followup"
            value={filters.follow_up ?? ''}
            onChange={(v) => onChange({ follow_up: v || undefined })}
            options={FOLLOW_UPS.map((k) => ({ key: k, label: t(`followUps.${k}`) }))}
          />

          {choiceFields.map((field) => (
            <FilterChips
              key={field.key}
              className="col-span-full"
              label={field.label}
              allLabel={t('common.all')}
              testId={`filter-cf-${field.key}`}
              value={answerOf(field.key)}
              onChange={(v) => setAnswer(field.key, v)}
              options={field.type === 'boolean'
                ? [{ key: '1', label: t('common.yes') }, { key: '0', label: t('common.no') }]
                : field.options.map((o) => ({ key: o, label: o }))}
            />
          ))}

          <DateRangeBar
            className="col-span-full"
            from={filters.date_from ?? ''}
            to={filters.date_to ?? ''}
            onChange={(range) => onChange({ date_from: range.from || undefined, date_to: range.to || undefined })}
            testId="filter-range"
          />

          <Input
            type="date"
            value={filters.date_from ?? ''}
            onChange={(e) => onChange({ date_from: e.target.value || undefined })}
            aria-label={t('common.from')}
            data-testid="filter-date-from"
          />

          <Input
            type="date"
            value={filters.date_to ?? ''}
            onChange={(e) => onChange({ date_to: e.target.value || undefined })}
            aria-label={t('common.to')}
            data-testid="filter-date-to"
          />
        </div>
      )}
    </div>
  )
}
