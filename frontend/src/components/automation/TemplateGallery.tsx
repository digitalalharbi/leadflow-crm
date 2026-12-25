import { useMemo, useState } from 'react'
import { PlugZap, Sparkles } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilterChips } from '@/components/boards'
import { Button, Card, EmptyState } from '@/components/ui'
import { ACTION_ICON } from '@/components/automation/RuleFlowBoard'
import { neededServices, type Service } from '@/components/automation/RuleRow'
import type { RuleTemplate } from '@/features/automation'

/**
 * The ready-made rules, apart from the rules a workspace runs: one dense row each (name, the event it starts on, the
 * actions as icons, the channel it needs when that one is not connected), a search and the event as chips. Adding one
 * always adds it switched off.
 */
export function TemplateGallery({
  templates, installing, notReady, onInstall,
}: {
  templates: RuleTemplate[]
  installing: string | null
  /** Services that are not connected: a template that writes to one says so before it is added. */
  notReady: Service[]
  onInstall: (key: string) => void
}) {
  const { t } = useTranslation()
  const [search, setSearch] = useState('')
  const [trigger, setTrigger] = useState('')
  const events = useMemo(() => Array.from(new Set(templates.map((template) => template.trigger))), [templates])
  const shown = templates.filter((template) => (trigger === '' || template.trigger === trigger) && (search.trim() === '' || template.name.includes(search.trim())))

  if (templates.length === 0) {
    return <Card className="p-4" data-testid="template-gallery"><EmptyState title={t('automation.gallery.empty')} /></Card>
  }

  return (
    <section className="space-y-2" data-testid="template-gallery">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <FilterChips
          label={t('automation.tabs.templates')}
          testId="template-trigger"
          value={trigger}
          onChange={setTrigger}
          allLabel={`${t('automation.gallery.all')} · ${templates.length}`}
          options={events.map((key) => ({ key, label: `${t(`automation.trigger.${key}`)} · ${templates.filter((template) => template.trigger === key).length}` }))}
        />
        <input type="search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder={t('automation.gallery.search')} className="field !h-10 w-64 max-w-full" data-testid="template-search" />
      </div>

      {shown.length === 0 ? (
        <Card className="p-4"><EmptyState title={t('automation.gallery.noMatch')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <ul className="grid divide-y divide-[var(--color-border)] md:grid-cols-2 md:divide-y-0" data-testid="template-list">
            {shown.map((template) => {
              const needs = neededServices({ actions: template.actions }).filter((service) => notReady.includes(service))

              return (
                <li key={template.key} className="flex items-center gap-2.5 px-3 py-2.5 md:border-b md:border-[var(--color-border)]" data-testid={`template-${template.key}`}>
                  <div className="min-w-0 flex-1">
                    <span className="block truncate text-[0.9375rem] font-semibold" title={template.name}>{template.name}</span>
                    <span className="flex min-w-0 items-center gap-1.5 text-[0.8125rem] text-[var(--color-ink-muted)]">
                      <span className="min-w-0 truncate" title={t(`automation.trigger.${template.trigger}`)}>{t(`automation.trigger.${template.trigger}`)}</span>
                      <span className="flex shrink-0 items-center gap-0.5 text-[var(--brand)]">
                        {template.actions.slice(0, 4).map((action, i) => {
                          const Icon = ACTION_ICON[action.type]

                          return Icon ? <Icon key={i} className="size-3.5" aria-hidden /> : null
                        })}
                      </span>
                    </span>
                  </div>
                  {needs.length > 0 && (
                    <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] px-2 py-0.5 text-[0.75rem] font-semibold text-[color-mix(in_srgb,var(--color-warning)_80%,black)]" title={t('automation.waiting.hint', { service: needs.map((s) => t(`automation.waiting.${s}`)).join(' + ') })} data-testid={`template-needs-${template.key}`}>
                      <PlugZap className="size-3" aria-hidden />{t('automation.gallery.needs', { service: needs.map((s) => t(`automation.waiting.${s}`)).join(' + ') })}
                    </span>
                  )}
                  <Button size="sm" variant="outline" icon={<Sparkles className="size-3.5" aria-hidden />} loading={installing === template.key} data-testid={`install-${template.key}`} onClick={() => onInstall(template.key)}>
                    {t('automation.useTemplate')}
                  </Button>
                </li>
              )
            })}
          </ul>
        </Card>
      )}
    </section>
  )
}
