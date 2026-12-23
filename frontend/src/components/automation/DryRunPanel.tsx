import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { CheckCircle2, Search, XCircle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { PendingBlock } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { RuleFlowBoard } from '@/components/automation/RuleFlowBoard'
import { dryRunRule, type AutomationRule } from '@/features/automation'
import { fetchLeads } from '@/features/leads'
import { useApiError } from '@/hooks/useApiError'
import { cn } from '@/lib/cn'

/**
 * Try a rule on ONE lead without sending anything: pick the lead from the latest ones (or search), and the
 * rule's own board lights up with which conditions held and what each action would do right now.
 */
export function DryRunPanel({ rule }: { rule: AutomationRule }) {
  const { t } = useTranslation()
  const translateError = useApiError()
  const [search, setSearch] = useState('')
  const [lead, setLead] = useState('')

  const leads = useQuery({
    queryKey: ['dry-run-leads', search],
    queryFn: () => fetchLeads({ per_page: 8, search: search.trim() || undefined }),
    placeholderData: (previous) => previous,
  })

  const run = useQuery({
    queryKey: ['automation-dry-run', rule.id, lead],
    queryFn: () => dryRunRule(rule.id, lead),
    enabled: lead !== '',
  })

  return (
    <section className="space-y-3" data-testid="dry-run">
      <h3 className="text-[1.0625rem] font-bold">{t('automation.dryRun.title')}</h3>

      <label className="relative block">
        <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-[var(--color-ink-subtle)]" aria-hidden />
        <input
          type="search"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          placeholder={t('automation.dryRun.search')}
          aria-label={t('automation.dryRun.search')}
          className="h-10 w-full rounded-full bg-[var(--color-chrome-fill)] ps-9 pe-3 text-[0.9375rem] outline-none focus:ring-2 focus:ring-[var(--brand)]"
          data-testid="dry-run-search"
        />
      </label>

      <OptionChips
        label={t('automation.dryRun.pick')}
        testId="dry-run-lead"
        value={lead}
        onChange={setLead}
        options={(leads.data?.data ?? []).map((l) => ({ key: l.id, label: l.full_name }))}
      />

      {lead !== '' && (
        run.isLoading || run.isError ? (
          <PendingBlock className="h-40" failed={run.isError} onRetry={() => void run.refetch()} />
        ) : run.data ? (
          <div className="space-y-2">
            <div
              className={cn('flex items-center gap-2 rounded-full px-3 py-1.5 text-[0.9375rem] font-semibold', run.data.dry_run.matched ? 'bg-[color-mix(in_srgb,var(--color-success)_14%,transparent)] text-[var(--color-success)]' : 'bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] text-[var(--color-danger)]')}
              data-testid="dry-run-verdict"
              data-matched={String(run.data.dry_run.matched)}
            >
              {run.data.dry_run.matched ? <CheckCircle2 className="size-4" aria-hidden /> : <XCircle className="size-4" aria-hidden />}
              <span className="min-w-0 truncate">{run.data.dry_run.lead.name}</span>
              <span>· {t(run.data.dry_run.matched ? 'automation.dryRun.matched' : 'automation.dryRun.notMatched')}</span>
            </div>
            <RuleFlowBoard rule={rule} run={run.data.dry_run} testId="dry-run-board" />
          </div>
        ) : null
      )}
      {run.isError && <p className="t-caption text-[var(--color-danger)]">{translateError(run.error)}</p>}
    </section>
  )
}
