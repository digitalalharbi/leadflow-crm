import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow, ErrorState, MetricPill, Skeleton } from '@/components/ui'
import type { Tone } from '@/components/visual/tones'
import { fetchFormAftercare, type AftercareBucket, type AftercareStep } from '@/features/hub'
import { formatNumber } from '@/lib/format'

const STEPS: AftercareStep[] = ['assign', 'notify', 'reach']
const BUCKETS: [AftercareBucket, Tone][] = [['done', 'good'], ['approval', 'warn'], ['failed', 'bad'], ['waiting', 'neutral'], ['none', 'neutral']]

/**
 * After they registered: was the person given an owner, was someone told, did anyone reach out. One honest state per step, and every
 * number opens the list of exactly those people (the server counts and lists with the same rule). Nothing here sends: a step that waits
 * for a person's approval says so. A form nobody registered on shows a dash.
 */
export function FormAftercare({ formId }: { formId: string }) {
  const { t, i18n } = useTranslation()
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['form-aftercare', formId], queryFn: () => fetchFormAftercare(formId) })

  if (isLoading) return <Skeleton className="h-28" />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  return (
    <section className="space-y-1.5" data-testid="form-aftercare">
      <h3 className="t-caption">{t('hub.aftercare.title')}</h3>
      <CompactList>
        {STEPS.map((step) => {
          const row = data.steps[step]
          const href = (b: AftercareBucket) => `/leads?landing_form=${formId}&aftercare=${step}.${b}&date_from=${data.range.from}&date_to=${data.range.to}`
          const shown = BUCKETS.filter(([b]) => (row[b] ?? 0) > 0)

          return (
            <CompactRow key={step} testId={`aftercare-${step}`} title={t(`hub.aftercare.step.${step}`)} subtitle={t(`hub.aftercare.def.${step}`)}>
              <div className="mt-1 flex flex-wrap gap-1.5">
                {data.total === 0 && <span className="text-sm text-[var(--color-ink-muted)]" data-testid={`aftercare-${step}-empty`}>—</span>}
                {shown.map(([b, tone]) => (
                  <Link key={b} to={href(b)} data-testid={`aftercare-${step}-${b}`} className="min-w-0 max-w-full">
                    <MetricPill tone={tone} label={t(`hub.aftercare.bucket.${b}`)} value={formatNumber(row[b] as number, i18n.language)} />
                  </Link>
                ))}
              </div>
            </CompactRow>
          )
        })}
      </CompactList>
    </section>
  )
}
