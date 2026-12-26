import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Info, Sparkles } from 'lucide-react'
import { Link } from 'react-router-dom'
import { DecisionCard } from '@/components/ui'
import { KpiHint } from '@/components/insights/KpiHint'
import { useKpis } from '@/features/kpis'
import { fileProposal, useConversion, useLostRisk, useTodayPriorities, type BriefingAi, type RiskFinding } from '@/features/briefings'
import { can, useAuth } from '@/stores/auth'
import { useApiError } from '@/hooks/useApiError'
import { useIsPhone } from '@/hooks/useIsPhone'
import { useUi } from '@/stores/ui'

/**
 * Two reads that say why they say it: who is about to be lost, and what to do first today.
 *
 * Both come from the server over every lead the person may see, from the same rules the lead lists use, and both say
 * they use no language model. Filing a finding as a recommended action is the team's (it sends nothing); a person
 * approves it from the recommended-actions list.
 */
function AiNote({ ai, testId }: { ai?: BriefingAi; testId: string }) {
  const { t } = useTranslation()
  if (ai?.state !== 'used') return null

  return (
    <div className="rounded-[var(--radius-card)] bg-[var(--brand-soft)] p-3 text-[0.9375rem]" data-testid={testId}>
      <p className="flex flex-wrap items-center gap-2">
        <Sparkles className="size-4 text-[var(--brand)]" aria-hidden />
        <span className="min-w-0 flex-1">{ai.explanation}</span>
        <span className="rounded-full bg-[var(--color-surface)] px-2.5 py-0.5 text-[0.8125rem] font-semibold" data-testid={`${testId}-confidence`}>{t(`briefings.confidence.${ai.confidence ?? 'low'}`)}</span>
      </p>
      <p className="mt-1.5 flex flex-wrap gap-1.5 text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid={`${testId}-sources`}>
        <span>{t('briefings.sources')}</span>
        {ai.sources?.map((s) => (s.list ? <Link key={s.rule} to={s.list} className="font-semibold text-[var(--brand)] hover:underline">{t(`briefings.metric.${s.rule}`, { defaultValue: t(`briefings.step.${s.rule}`, { defaultValue: s.rule }) })} ({s.count ?? '—'})</Link> : <span key={s.rule} className="font-semibold">{t(`briefings.step.${s.rule}`, { defaultValue: s.rule })} ({s.count ?? '—'})</span>))}
      </p>
    </div>
  )
}

export function BriefingsPanel() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const risk = useLostRisk()
  const today = useTodayPriorities()
  const conversion = useConversion()
  const [filed, setFiled] = useState<string[]>([])
  const phone = useIsPhone()
  const [all, setAll] = useState(false)
  // Same rule as the server: filing needs every lead in view, not an external seat, and the analytics screen.
  const team = can.seeAllLeads(user) && !can.external(user) && can.has(user, 'analytics.view')
  const kpis = useKpis()

  const file = useMutation({
    mutationFn: (finding: RiskFinding) => fileProposal(finding),
    onSuccess: (_r, finding) => {
      setFiled((all) => [...all, finding.metric])
      toast(t('briefings.filed'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <div className="space-y-4" data-testid="briefings">
      <section className="space-y-2" data-testid="briefing-risk">
        <h2 className="flex items-center gap-2 text-[1rem] font-bold">
          {t('briefings.risk')}
          <span className="inline-flex" title={t(risk.data?.uses_ai ? 'briefings.modelNote' : 'briefings.rulesNote')} aria-label={t(risk.data?.uses_ai ? 'briefings.modelNote' : 'briefings.rulesNote')} role="img" data-testid="briefing-rules-note"><Info className="size-4 text-[var(--color-ink-subtle)]" aria-hidden /></span>
        </h2>
        <AiNote ai={risk.data?.ai} testId="briefing-ai" />
        {risk.data && risk.data.findings.length === 0 && <p className="text-[0.9375rem] text-[var(--color-ink-muted)]" data-testid="briefing-risk-clear">{t('briefings.riskClear')}</p>}
        <div className="grid gap-2 lg:grid-cols-2">
          {risk.data?.findings.map((f, i) => (
            <DecisionCard
              key={f.metric}
              testId={`risk-${f.metric}`}
              title={t(`briefings.metric.${f.metric}`)}
              severity={i === 0 ? 'high' : 'medium'}
              // The finding's figure is a lead rule: its definition and its list come from the one KPI registry.
              what={phone ? <span className="tabular-nums">{f.count}</span> : <span className="flex min-w-0 items-start gap-1.5"><span className="min-w-0 flex-1">{f.why}</span><KpiHint rule={f.metric} /></span>}
              dense={phone}
              why={phone ? <span className="flex min-w-0 items-start gap-1.5"><span className="min-w-0 flex-1">{f.why}</span><KpiHint rule={f.metric} /></span> : <span className="block truncate" title={f.evidence.map((e) => e.name).join('، ')}>{f.evidence.map((e) => `${e.name} (${t('briefings.idle', { count: e.days_idle })})`).join('، ')}</span>}
              owner={t(`briefings.role.${f.proposal.owner_role}`)}
              action={team
                ? { label: filed.includes(f.metric) ? t('briefings.alreadyFiled') : t('briefings.file'), onRun: () => file.mutate(f), disabled: filed.includes(f.metric) || file.isPending }
                : { label: t('briefings.open', { count: f.count }), href: kpis[f.metric]?.href ?? `/leads?view=${f.metric}` }}
            />
          ))}
        </div>
      </section>

      <section className="space-y-2" data-testid="briefing-today">
        <h2 className="text-[1rem] font-bold">{t('briefings.today')}</h2>
        <AiNote ai={today.data?.ai} testId="today-ai" />
        {today.data && today.data.items.length === 0 && <p className="text-[0.9375rem] text-[var(--color-ink-muted)]" data-testid="briefing-today-clear">{t('briefings.todayClear')}</p>}
        <div className="grid gap-2 lg:grid-cols-2">
          {today.data?.items.slice(0, phone && !all ? 3 : undefined).map((item) => (
            <DecisionCard
              key={item.id}
              compact
              dense={phone}
              testId={`today-${item.id}`}
              title={item.name}
              what={phone ? undefined : item.why}
              why={phone ? item.why : item.project?.name}
              severity={item.kind === 'first_contact' || item.kind === 'reply' ? 'high' : 'medium'}
              action={{ label: t('briefings.openLead'), href: `/leads/${item.id}` }}
            />
          ))}
        </div>
        {phone && today.data && today.data.items.length > 3 && (
          <button type="button" onClick={() => setAll((v) => !v)} aria-expanded={all} data-testid="today-toggle" className="pressable min-h-9 rounded-[var(--radius-pill)] bg-[var(--brand-soft)] px-3.5 text-[0.9375rem] font-semibold text-[var(--brand)]">
            {all ? t('briefings.showLess') : t('briefings.showAll', { count: today.data.items.length })}
          </button>
        )}
        {today.data && today.data.counts.total > today.data.items.length && (
          <p className="text-[0.875rem] text-[var(--color-ink-muted)]">{t('briefings.more', { shown: today.data.items.length, total: today.data.counts.total })}</p>
        )}
      </section>

      <section className="space-y-2" data-testid="briefing-conversion">
        <h2 className="text-[1rem] font-bold">{t('briefings.conversion')}</h2>
        <AiNote ai={conversion.data?.ai} testId="conversion-ai" />
        {conversion.data && conversion.data.total === 0 && <p className="text-[0.9375rem] text-[var(--color-ink-muted)]">{t('briefings.conversionClear')}</p>}
        <ul className="divide-y divide-[var(--color-line)] rounded-[var(--radius-card)] border border-[var(--color-line)]">
          {conversion.data && conversion.data.total > 0 && conversion.data.steps.map((s) => (
            <li key={s.step} className="flex min-h-9 items-center gap-3 px-3 text-[0.9375rem]" data-testid={`step-${s.step}`} data-leak={conversion.data?.biggest_leak === s.step}>
              <span className="min-w-0 flex-1 truncate font-semibold">{t(`briefings.step.${s.step}`)}</span>
              <span className="tabular-nums">{s.count}</span>
              <span className="w-14 text-end tabular-nums text-[var(--color-ink-muted)]">{s.rate === null ? '—' : `${s.rate}%`}</span>
              {conversion.data?.biggest_leak === s.step && <span className="rounded-full bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] px-2 text-[0.8125rem] font-semibold">{t('briefings.biggestLeak')}</span>}
            </li>
          ))}
        </ul>
      </section>
    </div>
  )
}
