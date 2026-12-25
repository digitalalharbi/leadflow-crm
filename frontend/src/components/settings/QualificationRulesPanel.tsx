import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Eye, ListChecks, Play, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { BoardCard, BoardGrid, Button, Card, CardBody, CardHeader, Input, PendingBlock } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import {
  fetchProjectQualificationRules, runQualificationRules, saveQualificationRules,
  type CriterionConfig, type CriterionKey, type RulesRun,
} from '@/features/qualification'
import { projectListQuery } from '@/features/leads'
import { useApiError } from '@/hooks/useApiError'
import { formatNumber } from '@/lib/format'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'

const ORDER: CriterionKey[] = ['reached', 'replied', 'responded_within', 'budget', 'form_answers', 'city', 'source']
const MINUTES = [15, 30, 60, 240, 1440]
const BUDGETS = [0, 100000, 300000, 500000, 1000000]
const ANSWERS = [1, 2, 3, 4]
const SOURCES = ['meta', 'tiktok', 'snapchat', 'google_ads', 'linkedin', 'landing_form', 'google_sheets', 'manual']

const stateOf = (c: CriterionConfig) => (!c.enabled ? 'off' : c.mode)

/**
 * The workspace's own qualification rules: which facts about a lead count, and how. No AI is involved.
 * Every criterion is one three-way chip (off, optional, required); a lead whose answer is missing stays
 * "needs review" and is never guessed. Trying the rules over the existing leads shows the counts first;
 * applying them is a second, separate tap.
 */
export function QualificationRulesPanel() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [preview, setPreview] = useState<RulesRun | null>(null)
  const [city, setCity] = useState('')
  // '' is the workspace's own rules; a project's id is that project's.
  const [project, setProject] = useState('')
  const projects = useQuery(projectListQuery)

  const { data, isError, refetch } = useQuery({ queryKey: ['qualification-rules', project], queryFn: () => fetchProjectQualificationRules(project) })

  const save = useMutation({
    mutationFn: (payload: Parameters<typeof saveQualificationRules>[0]) => saveQualificationRules(project ? { ...payload, project } : payload),
    onSuccess: (rules) => {
      queryClient.setQueryData(['qualification-rules', project], rules)
      void queryClient.invalidateQueries({ queryKey: ['qualification-board'] })
      setPreview(null)
      toast(t('common.saved'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const run = useMutation({
    mutationFn: runQualificationRules,
    onSuccess: (result) => {
      setPreview(result)
      if (!result.dry_run) {
        for (const key of ['qualification-board', 'leads', 'lead-segments']) void queryClient.invalidateQueries({ queryKey: [key] })
        toast(t('qualify.rules.applied', { n: result.changed }), 'success')
      }
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (!data) return <PendingBlock className="h-72" failed={isError} onRetry={() => void refetch()} />

  const setCriterion = (key: CriterionKey, patch: Partial<CriterionConfig>) => save.mutate({ criteria: { [key]: patch } })
  const setParams = (key: CriterionKey, params: CriterionConfig['params']) => setCriterion(key, { params })
  const pick = (key: CriterionKey, state: string) => setCriterion(key, state === 'off' ? { enabled: false } : { enabled: true, mode: state as 'required' | 'optional' })
  const num = (n: number) => formatNumber(n, i18n.language)

  return (
    <Card data-testid="qualification-rules">
      <CardHeader title={t('qualify.rules.title')} description={t('qualify.rules.hint')} />
      <CardBody className="space-y-4">
        {(projects.data?.length ?? 0) > 0 && (
          <div className="space-y-1" data-testid="qrules-scope">
            <OptionChips
              label={t('qualify.rules.scope')}
              testId="qrules-project"
              value={project}
              onChange={setProject}
              options={[{ key: '', label: t('qualify.rules.wholeWorkspace') }, ...(projects.data ?? []).slice(0, 12).map((p) => ({ key: p.id, label: p.name }))]}
            />
            {project !== '' && data.inherits_workspace && <p className="t-caption">{t('qualify.rules.inherits')}</p>}
          </div>
        )}
        <div className="flex flex-wrap items-center gap-3 rounded-xl bg-[var(--color-surface-muted)] px-3 py-2.5">
          <span className="text-[0.9375rem] font-semibold">{t('qualify.rules.auto')}</span>
          <OptionChips
            label={t('qualify.rules.auto')}
            testId="qrules-enabled"
            value={data.is_enabled ? 'on' : 'off'}
            options={[{ key: 'on', label: t('qualify.rules.on') }, { key: 'off', label: t('qualify.rules.off') }]}
            onChange={(k) => save.mutate({ is_enabled: k === 'on' })}
          />
        </div>

        <BoardGrid as="ul" fill min="20rem">
          {ORDER.map((key) => {
            // A rules record from before a criterion existed has no entry for it: it reads as switched off, never as a crash.
            const c = data.criteria?.[key] ?? { enabled: false, mode: 'optional' as const, params: {} }
            const state = stateOf(c)

            return (
              <BoardCard
                key={key}
                as="li"
                testId={`qrule-${key}`}
                attrs={{ 'data-state': state }}
                tone={c.enabled ? (c.mode === 'required' ? 'brand' : 'good') : 'neutral'}
                icon={ListChecks}
                className={!c.enabled ? 'opacity-70' : undefined}
                title={t(`qualify.criteria.${key}.name`)}
                badge={
                  <OptionChips
                    label={t(`qualify.criteria.${key}.name`)}
                    testId={`qrule-${key}-state`}
                    value={state}
                    options={[{ key: 'off', label: t('qualify.rules.off') }, { key: 'optional', label: t('qualify.rules.optional') }, { key: 'required', label: t('qualify.rules.required') }]}
                    onChange={(k) => pick(key, k)}
                  />
                }
                foot={c.enabled && ['responded_within', 'budget', 'form_answers', 'source', 'city'].includes(key) ? (
                  <div className="w-full space-y-2">

                {c.enabled && key === 'responded_within' && (
                  <OptionChips label={t('qualify.rules.minutes')} testId="qrule-minutes" value={String(c.params.minutes ?? 60)} onChange={(k) => setParams(key, { minutes: Number(k) })}
                    options={MINUTES.map((m) => ({ key: String(m), label: m >= 60 ? t('qualify.rules.hours', { n: m / 60 }) : t('qualify.rules.mins', { n: m }) }))} />
                )}
                {c.enabled && key === 'budget' && (
                  <OptionChips label={t('qualify.rules.budgetMin')} testId="qrule-budget-min" value={String(c.params.min ?? 0)} onChange={(k) => setParams(key, { min: Number(k) || null })}
                    options={BUDGETS.map((b) => ({ key: String(b), label: b === 0 ? t('qualify.rules.anyBudget') : `≥ ${num(b)}` }))} />
                )}
                {c.enabled && key === 'form_answers' && (
                  <OptionChips label={t('qualify.rules.answersMin')} testId="qrule-answers-min" value={String(c.params.min ?? 2)} onChange={(k) => setParams(key, { min: Number(k) })}
                    options={ANSWERS.map((n) => ({ key: String(n), label: t('qualify.rules.answers', { n }) }))} />
                )}
                {c.enabled && key === 'source' && (
                  <div className="flex flex-wrap gap-1" role="group" aria-label={t('qualify.criteria.source.name')} data-testid="qrule-sources">
                    {SOURCES.map((s) => {
                      const on = (c.params.values ?? []).includes(s)

                      return (
                        <button key={s} type="button" aria-pressed={on} data-testid={`qrule-source-${s}`}
                          onClick={() => setParams(key, { values: on ? (c.params.values ?? []).filter((v) => v !== s) : [...(c.params.values ?? []), s] })}
                          className={cn('pressable rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium', on ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
                          {s}
                        </button>
                      )
                    })}
                  </div>
                )}
                {c.enabled && key === 'city' && (
                  <div className="flex min-w-0 flex-wrap items-center gap-1" data-testid="qrule-cities">
                    {(c.params.values ?? []).map((v) => (
                      <button key={v} type="button" title={v} onClick={() => setParams(key, { values: (c.params.values ?? []).filter((x) => x !== v) })}
                        className="pressable inline-flex max-w-32 items-center gap-1 rounded-full bg-[var(--brand)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--brand-ink)]">
                        <span className="truncate">{v}</span><X className="size-3 shrink-0" aria-hidden />
                      </button>
                    ))}
                    <Input
                      aria-label={t('qualify.criteria.city.name')}
                      value={city}
                      placeholder={t('qualify.rules.addCity')}
                      data-testid="qrule-city-input"
                      className="h-8 w-32"
                      onChange={(e) => setCity(e.target.value)}
                      onKeyDown={(e) => {
                        if (e.key === 'Enter' && city.trim() !== '') {
                          e.preventDefault()
                          setParams(key, { values: [...new Set([...(c.params.values ?? []), city.trim()])] })
                          setCity('')
                        }
                      }}
                    />
                  </div>
                )}
                  </div>
                ) : undefined}
              />
            )
          })}
        </BoardGrid>

        <div className="flex flex-wrap items-center gap-2">
          <span className="text-[0.9375rem] font-semibold">{t('qualify.rules.minMatches')}</span>
          <OptionChips label={t('qualify.rules.minMatches')} testId="qrules-min" value={String(data.min_matches)} onChange={(k) => save.mutate({ min_matches: Number(k) })}
            options={[0, 1, 2, 3, 4].map((n) => ({ key: String(n), label: num(n) }))} />
        </div>

        <div className="flex flex-wrap items-center gap-2 border-t border-[var(--color-line)] pt-3">
          <Button size="sm" variant="secondary" loading={run.isPending && run.variables === true} onClick={() => run.mutate(true)} data-testid="qrules-try">
            <Eye className="size-4" aria-hidden />{t('qualify.rules.try')}
          </Button>
          {preview?.dry_run && (
            <Button size="sm" loading={run.isPending && run.variables === false} onClick={() => run.mutate(false)} data-testid="qrules-apply">
              <Play className="size-4" aria-hidden />{t('qualify.rules.apply', { n: preview.changed })}
            </Button>
          )}
        </div>

        {preview && (
          <div className="flex flex-wrap items-center gap-1.5" data-testid="qrules-preview" data-dry-run={preview.dry_run}>
            <span className="text-[0.875rem] font-semibold">{t(preview.dry_run ? 'qualify.rules.wouldChange' : 'qualify.rules.changed', { n: preview.changed, scanned: preview.scanned })}</span>
            {Object.entries(preview.by_status).map(([status, n]) => (
              <span key={status} className="rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium" data-testid={`qrules-preview-${status}`}>
                {t(`qualify.status.${status}`)} · {num(n)}
              </span>
            ))}
          </div>
        )}
      </CardBody>
    </Card>
  )
}
