import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Users } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { previewMatchNow, type RuleConditionItem } from '@/features/automation'
import { useDebounced } from '@/hooks/useDebounced'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

/** A condition as the server takes it: values of a bracket's rows cleaned alike, an empty value as null. */
const clean = (c: { field: string; operator: string; value?: unknown }) => ({
  field: c.field,
  operator: c.operator,
  value: c.operator === 'exists' || c.operator === 'not_exists' ? null : (c.value ?? null),
})

function wire(items: RuleConditionItem[]): unknown[] {
  return items.map((item) => ('group' in item ? { group: item.group, conditions: item.conditions.map(clean) } : clean(item)))
}

/**
 * How many open leads the conditions match right now, as one strip: the number, a bar of "of all open",
 * and a few names. The count comes from the same matcher the rule cards and the Leads list use, so the
 * saved rule's strip opens exactly the rows it counted. Nothing is sent. Half-typed conditions the server
 * refuses read as a dash, never as zero.
 */
export function LiveMatch({ conditions, match, ruleId, testId = 'live-match' }: { conditions: RuleConditionItem[]; match: string; ruleId?: string; testId?: string }) {
  const { t, i18n } = useTranslation()
  const payload = useDebounced({ conditions: wire(conditions), condition_match: match }, 450)
  const key = JSON.stringify(payload)

  const q = useQuery({
    queryKey: ['automation-match-now', key],
    queryFn: () => previewMatchNow(payload),
    retry: false,
    placeholderData: (previous) => previous,
  })

  const data = q.data
  const share = data && data.scanned > 0 ? Math.round((data.count / data.scanned) * 100) : null
  const fmt = (n: number) => formatNumber(n, i18n.language)

  const body = (
    <>
      <span className="inline-flex size-8 shrink-0 items-center justify-center rounded-full bg-[var(--brand-soft)] text-[var(--brand)]"><Users className="size-4" aria-hidden /></span>
      <span className="text-[1.375rem] font-extrabold tabular-nums leading-none" dir="ltr" data-testid={`${testId}-count`}>
        {data ? `${fmt(data.count)}${data.capped ? '+' : ''}` : '—'}
      </span>
      <span className="min-w-0 flex-1">
        <span className="block truncate text-[0.875rem] font-semibold" title={t('automation.designer.matchNow')}>{t('automation.designer.matchNow')}</span>
        <span className="relative mt-1 block h-1.5 overflow-hidden rounded-full bg-[var(--color-border)]" aria-hidden>
          <span className="absolute inset-y-0 start-0 rounded-full bg-[var(--brand)] transition-all" style={{ width: `${share ?? 0}%` }} />
        </span>
      </span>
      {data && data.examples.length > 0 && (
        <span className="hidden min-w-0 max-w-[40%] flex-wrap gap-1 sm:flex" aria-hidden>
          {data.examples.slice(0, 3).map((example) => (
            <span key={example.id} className="max-w-24 truncate rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem]" title={example.full_name}>{example.full_name}</span>
          ))}
        </span>
      )}
    </>
  )

  const shell = cn('flex items-center gap-3 rounded-[var(--radius-card)] bg-[var(--color-surface-muted)] px-3 py-2.5', q.isFetching && 'opacity-80')
  const hint = data ? t('automation.designer.matchOf', { count: fmt(data.count), scanned: fmt(data.scanned) }) : t('automation.designer.matchUnknown')

  return ruleId && data ? (
    <Link to={`/leads?rule_match=${ruleId}`} className={shell} title={hint} data-testid={testId}>{body}</Link>
  ) : (
    <div className={shell} title={hint} data-testid={testId}>{body}</div>
  )
}
