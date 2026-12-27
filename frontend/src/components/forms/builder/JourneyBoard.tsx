import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Info, TriangleAlert } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { ErrorState, Skeleton } from '@/components/ui'
import { fetchAllJourney, fetchFormJourney, type JourneyBy, type JourneyCounts, type JourneyData } from '@/features/hub'
import { formatNumber } from '@/lib/format'

const PERIODS = [7, 30, 90]

/** A percentage that is not computable is a dash, never a zero. */
const pct = (v: number | null) => (v === null ? '—' : `${v}%`)

/**
 * The session board of a landing page, or of all of them: who was shown the page, who started the form, who pressed the button and who the server
 * accepted — in sessions, with the sample behind each number, and where people stopped by field. One component for one page and for the workspace.
 */
export function JourneyBoard({ formId, project, groups: kinds }: { formId?: string; project?: string; groups: JourneyBy[] }) {
  const { t, i18n } = useTranslation()
  const [days, setDays] = useState(30)
  const [by, setBy] = useState<JourneyBy>(kinds[0])
  const [face, setFace] = useState<'funnel' | 'groups' | 'fields'>('funnel')
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['landing-journey', formId ?? 'all', project ?? '', days, by],
    queryFn: () => (formId ? fetchFormJourney(formId, days, by) : fetchAllJourney(days, by, project)),
  })
  const n = (v: number) => formatNumber(v, i18n.language)

  return (
    <section className="space-y-3" data-testid="journey-board">
      <div className="flex flex-wrap items-center gap-2">
        <OptionChips label={t('hub.journey.period')} testId="journey-period" value={String(days)} onChange={(k) => setDays(Number(k))} options={PERIODS.map((d) => ({ key: String(d), label: t('dashboard.lastDays', { count: d }) }))} />
        <OptionChips label={t('hub.journey.by.label')} testId="journey-by" value={by} onChange={(k) => setBy(k as JourneyBy)} options={kinds.map((k) => ({ key: k, label: t(`hub.journey.by.${k}`) }))} />
      </div>

      {isLoading && <Skeleton className="h-56" />}
      {isError && <ErrorState onRetry={() => void refetch()} />}
      {data && (
        <>
          {/* On a phone the funnel, the groups and the fields are one panel switched by chips. */}
          <OptionChips
            label={t('hub.journey.by.label')}
            testId="journey-face"
            className="sm:hidden"
            value={face}
            onChange={(k) => setFace(k as 'funnel' | 'groups' | 'fields')}
            options={[{ key: 'funnel', label: t('hub.journey.faceFunnel') }, { key: 'groups', label: t(`hub.journey.by.${by}`) }, ...(data.fields.length > 0 ? [{ key: 'fields', label: t('hub.journey.fields') }] : [])]}
          />
          <div className={face !== 'funnel' ? 'max-sm:hidden' : undefined}><Funnel counts={data.totals} n={n} /></div>
          <div className={face !== 'groups' ? 'max-sm:hidden' : undefined}><Groups data={data} n={n} /></div>
          {data.fields.length > 0 && <div className={face !== 'fields' ? 'max-sm:hidden' : undefined}><Fields fields={data.fields} n={n} /></div>}
        </>
      )}
    </section>
  )
}

/** The sample that stands behind a number, said beside it; a small one is marked, never hidden. */
function Sample({ counts, n }: { counts: JourneyCounts; n: (v: number) => string }) {
  const { t } = useTranslation()

  return (
    <span
      className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[0.75rem] font-bold tabular-nums ${counts.low_sample ? 'bg-[var(--color-warning-soft,#fef3c7)] text-[var(--color-warning)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]'}`}
      title={counts.low_sample ? t('hub.journey.lowSample') : t('hub.journey.sample')}
      data-testid="journey-sample"
    >
      {counts.low_sample && <TriangleAlert className="size-3" aria-hidden />}
      {t('hub.journey.sessions', { n: n(counts.sample_size) })}
    </span>
  )
}

function Funnel({ counts, n }: { counts: JourneyCounts; n: (v: number) => string }) {
  const { t } = useTranslation()
  const steps: [string, number][] = [
    ['eligible', counts.eligible_sessions], ['started', counts.started_sessions], ['attempted', counts.attempted_sessions], ['accepted', counts.accepted_sessions],
  ]
  const top = Math.max(1, counts.eligible_sessions)

  return (
    <div className="rounded-2xl border border-[var(--color-line)] p-3" data-testid="journey-funnel">
      <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
        <div className="flex flex-wrap gap-2">
          {([['start_rate', counts.start_rate], ['completion_rate', counts.completion_rate], ['conversion_rate', counts.conversion_rate]] as const).map(([k, v]) => (
            <span key={k} className="inline-flex items-baseline gap-1 rounded-xl bg-[var(--color-surface-muted)] px-2.5 py-1" title={t(`hub.journey.tip.${k}`)} data-testid={`journey-${k}`}>
              <b className="tabular text-[1.0625rem]">{pct(v)}</b>
              <span className="t-caption">{t(`hub.journey.rate.${k}`)}</span>
              <Info className="size-3 text-[var(--color-ink-subtle)]" aria-hidden />
            </span>
          ))}
        </div>
        <Sample counts={counts} n={n} />
      </div>
      <ol className="space-y-1">
        {steps.map(([k, v]) => (
          <li key={k} className="grid grid-cols-[5.5rem_minmax(0,1fr)_3rem] items-center gap-2 text-[0.875rem]" data-testid={`journey-step-${k}`}>
            <span className="truncate">{t(`hub.journey.step.${k}`)}</span>
            <span className="h-2.5 overflow-hidden rounded-full bg-[var(--color-surface-sunken)]"><span className="block h-full rounded-full bg-[var(--brand)]" data-chart-mark style={{ width: `${Math.min(100, (v / top) * 100)}%` }} /></span>
            <span className="tabular text-end">{n(v)}</span>
          </li>
        ))}
      </ol>
      <dl className="mt-3 grid grid-cols-4 gap-1.5 text-center">
        {([['unique_leads', counts.unique_leads], ['qualified', counts.qualified], ['visits', counts.visits], ['won', counts.won]] as const).map(([k, v]) => (
          <div key={k} className="rounded-xl bg-[var(--color-surface-muted)] px-1 py-1.5" data-testid={`journey-${k}`}>
            <dd className="tabular font-bold">{n(v)}</dd>
            <dt className="t-caption truncate" title={t(`hub.journey.people.${k}`)}>{t(`hub.journey.people.${k}`)}</dt>
          </div>
        ))}
      </dl>
      {(counts.rejected_sessions > 0 || counts.duplicate_sessions > 0) && (
        <p className="mt-2 flex gap-3 text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid="journey-refused">
          <span>{t('hub.journey.rejected', { n: n(counts.rejected_sessions) })}</span>
          <span>{t('hub.journey.duplicate', { n: n(counts.duplicate_sessions) })}</span>
        </p>
      )}
    </div>
  )
}

function Groups({ data, n }: { data: JourneyData; n: (v: number) => string }) {
  const { t } = useTranslation()

  if (data.groups.length === 0) return <p className="t-caption text-[var(--color-ink-subtle)]" data-testid="journey-empty">{t('hub.journey.empty')}</p>

  const top = Math.max(1, ...data.groups.map((g) => g.eligible_sessions))

  return (
    <ul className="grid gap-2 sm:grid-cols-2" data-testid="journey-groups">
      {data.groups.map((g) => (
        <li key={g.key || 'none'} className="min-w-0 rounded-2xl border border-[var(--color-line)] p-3" data-testid={`journey-group-${g.key || 'none'}`}>
          <div className="mb-1.5 flex items-center justify-between gap-2">
            <span className="min-w-0 truncate font-bold" title={g.label ?? g.key}>{g.label || g.key || t('hub.journey.none')}</span>
            <Sample counts={g} n={n} />
          </div>
          <span className="block h-2 overflow-hidden rounded-full bg-[var(--color-surface-sunken)]"><span className="block h-full rounded-full bg-[var(--brand)]" data-chart-mark style={{ width: `${(g.eligible_sessions / top) * 100}%` }} /></span>
          <div className="mt-2 grid grid-cols-4 gap-1 text-center text-[0.8125rem]">
            <Mark label={t('hub.journey.rate.start_rate')} value={pct(g.start_rate)} />
            <Mark label={t('hub.journey.rate.completion_rate')} value={pct(g.completion_rate)} />
            <Mark label={t('hub.journey.people.unique_leads')} value={n(g.unique_leads)} />
            <Mark label={t('hub.journey.people.won')} value={n(g.won)} />
          </div>
        </li>
      ))}
    </ul>
  )
}

function Mark({ label, value }: { label: string; value: string }) {
  return (
    <div className="min-w-0 rounded-lg bg-[var(--color-surface-muted)] px-1 py-1">
      <b className="tabular block">{value}</b>
      <span className="t-caption block truncate" title={label}>{label}</span>
    </div>
  )
}

/** Where sessions stopped, by field: a count of sessions, never an answer. */
function Fields({ fields, n }: { fields: JourneyData['fields']; n: (v: number) => string }) {
  const { t } = useTranslation()
  const top = Math.max(1, ...fields.map((f) => f.error_sessions + f.left_here_sessions))

  return (
    <div className="rounded-2xl border border-[var(--color-line)] p-3" data-testid="journey-fields">
      <h3 className="mb-2 font-extrabold">{t('hub.journey.fields')}</h3>
      <ul className="space-y-1.5">
        {fields.map((f) => (
          <li key={f.field} className="grid grid-cols-[7rem_minmax(0,1fr)_5.5rem] items-center gap-2 text-[0.875rem]" data-testid={`journey-field-${f.field}`}>
            <span className="truncate" title={f.label ?? f.field}>{f.label ?? f.field}</span>
            <span className="flex h-2.5 overflow-hidden rounded-full bg-[var(--color-surface-sunken)]">
              <span className="h-full bg-[var(--color-danger)]" data-chart-mark style={{ width: `${(f.error_sessions / top) * 100}%` }} title={t('hub.journey.errors', { n: n(f.error_sessions) })} />
              <span className="h-full bg-[var(--color-warning)]" data-chart-mark style={{ width: `${(f.left_here_sessions / top) * 100}%` }} title={t('hub.journey.leftHere', { n: n(f.left_here_sessions) })} />
            </span>
            <span className="tabular text-end text-[0.8125rem]">{n(f.error_sessions)} · {n(f.left_here_sessions)}</span>
          </li>
        ))}
      </ul>
    </div>
  )
}
