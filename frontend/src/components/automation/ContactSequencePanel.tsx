import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Plus, RotateCcw, Trash2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, PendingBlock, Textarea } from '@/components/ui'
import { DurationField, useDurationLabel } from '@/components/automation/DurationField'
import { OptionChips } from '@/components/boards/FilterChips'
import { fetchSequence, fetchSequenceRuns, retrySequenceRun, saveSequence, type ContactSequence, type SequenceStatus } from '@/features/automation'
import { useApiError } from '@/hooks/useApiError'
import { formatRelative } from '@/lib/format'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'

/** Minutes between tries, after the first. The server keeps whatever the workspace saved; these are the quick choices. */
const PACES: Record<string, number[]> = {
  gentle: [1440, 2880, 4320],
  standard: [180, 1440, 2880, 4320],
  intensive: [60, 180, 720, 1440],
}

const STATUSES: SequenceStatus[] = ['active', 'completed', 'stopped', 'exhausted', 'failed']

/** Words that really stop messages on the server; the line below the message must name one (the server decides). */
const STOP_WORDS = ['stop', 'unsubscribe', 'opt out', 'optout', 'ايقاف', 'إيقاف', 'توقف', 'الغاء', 'إلغاء']
const footerWorks = (footer: string) => STOP_WORDS.some((w) => footer.toLowerCase().includes(w))

const FIRST_PRESETS = [5, 15, 30, 60, 120]
const GAP_PRESETS = [60, 180, 720, 1440, 2880]
const PLACEHOLDERS = ['name', 'agent', 'company', 'project'] as const

const paceOf = (gaps: number[]) => Object.keys(PACES).find((key) => PACES[key].join() === gaps.join()) ?? 'custom'

/** The gaps between tries as rows the workspace can set to any whole number of minutes inside the server's limits. */
function GapsEditor({ sequence, busy, onSave }: { sequence: ContactSequence; busy: boolean; onSave: (gaps: number[]) => void }) {
  const { t } = useTranslation()
  const labelOf = useDurationLabel()
  const [gaps, setGaps] = useState<number[]>(sequence.gaps)
  const [min, max] = sequence.limits.gaps
  const changed = gaps.join() !== sequence.gaps.join()

  return (
    <div className="space-y-2 rounded-2xl bg-[var(--color-chrome-fill)] p-2.5" data-testid="sequence-gaps">
      {gaps.map((gap, index) => (
        <div key={index} className="flex flex-wrap items-start gap-2" data-testid={`sequence-gap-${index}`}>
          <span className="t-caption mt-2 w-16 shrink-0 tabular-nums" title={labelOf(gap)}>{t('automation.sequence.afterTry', { n: index + 1 })}</span>
          <div className="min-w-0 flex-1">
            <DurationField label={t('automation.sequence.afterTry', { n: index + 1 })} testId={`sequence-gap-field-${index}`} value={gap} presets={GAP_PRESETS} limits={sequence.limits.gap}
              onCommit={(minutes) => setGaps((all) => all.map((g, i) => (i === index ? minutes : g)))} />
          </div>
          {gaps.length > min && (
            <button type="button" aria-label={t('automation.sequence.removeGap')} title={t('automation.sequence.removeGap')} data-testid={`sequence-gap-remove-${index}`}
              onClick={() => setGaps((all) => all.filter((_, i) => i !== index))} className="pressable mt-0.5 grid size-9 place-items-center rounded-full bg-[var(--color-surface)]">
              <Trash2 className="size-4" aria-hidden />
            </button>
          )}
        </div>
      ))}
      <div className="flex flex-wrap items-center gap-2">
        {gaps.length < max && (
          <button type="button" data-testid="sequence-gap-add" onClick={() => setGaps((all) => [...all, all.at(-1) ?? 1440])}
            className="pressable inline-flex h-9 items-center gap-1.5 rounded-full bg-[var(--color-surface)] px-3 text-[0.875rem] font-medium">
            <Plus className="size-4" aria-hidden />{t('automation.sequence.addGap')}
          </button>
        )}
        <button type="button" disabled={!changed || busy} data-testid="sequence-gaps-save" onClick={() => onSave(gaps)}
          className="pressable ms-auto inline-flex h-9 items-center gap-1.5 rounded-full bg-[var(--brand)] px-3.5 text-[0.875rem] font-semibold text-[var(--brand-ink)] disabled:opacity-40">
          <Check className="size-4" aria-hidden />{t('automation.sequence.apply')}
        </button>
      </div>
    </div>
  )
}

/** The wording offered on WhatsApp and the opt-out line that always ends it, with a sample bubble beside the editor. */
function MessageCard({ sequence, busy, onSave }: { sequence: ContactSequence; busy: boolean; onSave: (patch: { message_template: string | null; opt_out_footer: string | null }) => void }) {
  const { t } = useTranslation()
  const [template, setTemplate] = useState(sequence.message_template ?? '')
  const [footer, setFooter] = useState(sequence.opt_out_footer ?? '')
  const shownTemplate = template.trim() || sequence.defaults.message_template
  const shownFooter = footer.trim() && footerWorks(footer) ? footer.trim() : sequence.defaults.opt_out_footer
  const footerBad = footer.trim() !== '' && !footerWorks(footer)
  const sample: Record<string, string> = { name: t('automation.sequence.sample.name'), agent: t('automation.sequence.sample.agent'), company: t('automation.sequence.sample.company'), project: t('automation.sequence.sample.project') }
  const text = shownTemplate.replace(/\{\{\s*(\w+)\s*\}\}/g, (_, key: string) => sample[key] ?? '').replace(/[ \t]{2,}/g, ' ').trim()
  const changed = template.trim() !== (sequence.message_template ?? '') || footer.trim() !== (sequence.opt_out_footer ?? '')

  return (
    <Card>
      <CardBody className="space-y-3" data-testid="sequence-message">
        <h3 className="text-[1.0625rem] font-bold">{t('automation.sequence.messageTitle')}</h3>
        <Textarea value={template} maxLength={sequence.limits.template} placeholder={sequence.defaults.message_template} aria-label={t('automation.sequence.messageTitle')} data-testid="sequence-template"
          onChange={(e) => setTemplate(e.target.value)} />
        <div className="flex flex-wrap items-center gap-1" role="group" aria-label={t('automation.sequence.placeholders')}>
          {PLACEHOLDERS.map((key) => (
            <button key={key} type="button" data-testid={`sequence-ph-${key}`} onClick={() => setTemplate((v) => `${v}${v && !v.endsWith(' ') ? ' ' : ''}{{${key}}}`)}
              className="pressable rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium">{t(`automation.sequence.sample.${key}Tag`)}</button>
          ))}
        </div>
        <div>
          <input type="text" value={footer} maxLength={sequence.limits.footer} placeholder={sequence.defaults.opt_out_footer} aria-label={t('automation.sequence.footerTitle')} aria-invalid={footerBad}
            data-testid="sequence-footer" onChange={(e) => setFooter(e.target.value)} className="field h-10 w-full" />
          {footerBad && <p role="alert" data-testid="sequence-footer-problem" className="mt-1 text-[0.8125rem] font-medium text-[var(--color-status-lost)]">{t('automation.sequence.footerNeedsWord')}</p>}
        </div>
        <div className="max-w-sm rounded-2xl rounded-ss-sm bg-[color-mix(in_srgb,var(--color-success)_14%,transparent)] p-3 text-[0.9375rem] leading-relaxed" data-testid="sequence-bubble" title={t('automation.sequence.sampleHint')}>
          <p className="whitespace-pre-wrap break-words">{text}</p>
          <p className="t-caption mt-2 break-words border-t border-[var(--color-border)] pt-1.5" data-testid="sequence-bubble-footer">{shownFooter}</p>
        </div>
        <div className="flex items-center gap-2">
          <button type="button" disabled={!changed || busy || footerBad} data-testid="sequence-message-save"
            onClick={() => onSave({ message_template: template.trim() || null, opt_out_footer: footer.trim() || null })}
            className="pressable inline-flex h-9 items-center gap-1.5 rounded-full bg-[var(--brand)] px-3.5 text-[0.875rem] font-semibold text-[var(--brand-ink)] disabled:opacity-40">
            <Check className="size-4" aria-hidden />{t('automation.sequence.apply')}
          </button>
        </div>
      </CardBody>
    </Card>
  )
}

/** A different wording for each attempt: pick the attempt, write it, see the bubble the rep will be offered. Blank means the general wording. */
function StepMessagesCard({ sequence, busy, onSave }: { sequence: ContactSequence; busy: boolean; onSave: (steps: (string | null)[]) => void }) {
  const { t } = useTranslation()
  const attempts = Array.from({ length: sequence.max_attempts }, (_, i) => i)
  const [steps, setSteps] = useState<string[]>(() => attempts.map((i) => sequence.step_messages[i] ?? ''))
  const [at, setAt] = useState(0)
  const own = steps[at] ?? ''
  const general = sequence.message_template?.trim() || sequence.defaults.message_template
  const sample: Record<string, string> = { name: t('automation.sequence.sample.name'), agent: t('automation.sequence.sample.agent'), company: t('automation.sequence.sample.company'), project: t('automation.sequence.sample.project') }
  const text = (own.trim() || general).replace(/\{\{\s*(\w+)\s*\}\}/g, (_, key: string) => sample[key] ?? '').replace(/[ \t]{2,}/g, ' ').trim()
  const saved = attempts.map((i) => (sequence.step_messages[i] ?? '').trim())
  const changed = steps.some((value, i) => value.trim() !== saved[i])
  const unknown = [...own.matchAll(/\{\{\s*([^{}\s]*)\s*\}\}/g)].map((m) => m[1].toLowerCase()).filter((key) => !sequence.placeholders.includes(key))
  const edit = (value: string) => setSteps((all) => all.map((v, i) => (i === at ? value : v)))

  return (
    <Card>
      <CardBody className="space-y-3" data-testid="sequence-steps">
        <h3 className="text-[1.0625rem] font-bold">{t('automation.sequence.stepsTitle')}</h3>
        <OptionChips label={t('automation.sequence.stepsTitle')} testId="sequence-step-pick" value={String(at)} onChange={(key) => setAt(Number(key))}
          options={attempts.map((i) => ({ key: String(i), label: `${i + 1}${steps[i]?.trim() ? ' ●' : ''}` }))} />
        <Textarea value={own} maxLength={sequence.limits.template} placeholder={general} aria-label={t('automation.sequence.stepWording', { n: at + 1 })} data-testid="sequence-step-text"
          aria-invalid={unknown.length > 0} onChange={(e) => edit(e.target.value)} />
        <div className="flex flex-wrap items-center gap-1" role="group" aria-label={t('automation.sequence.placeholders')}>
          {PLACEHOLDERS.map((key) => (
            <button key={key} type="button" data-testid={`sequence-step-ph-${key}`} onClick={() => edit(`${own}${own && !own.endsWith(' ') ? ' ' : ''}{{${key}}}`)}
              className="pressable rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium">{t(`automation.sequence.sample.${key}Tag`)}</button>
          ))}
          {own.trim() && (
            <button type="button" title={t('automation.sequence.useGeneral')} aria-label={t('automation.sequence.useGeneral')} data-testid="sequence-step-clear" onClick={() => edit('')}
              className="pressable ms-auto grid size-8 place-items-center rounded-full bg-[var(--color-chrome-fill)]"><RotateCcw className="size-4" aria-hidden /></button>
          )}
        </div>
        {unknown.length > 0 && <p role="alert" data-testid="sequence-step-problem" className="text-[0.8125rem] font-medium text-[var(--color-status-lost)]">{t('automation.sequence.unknownPlaceholder', { name: unknown.join('، ') })}</p>}
        <div className="max-w-sm rounded-2xl rounded-ss-sm bg-[color-mix(in_srgb,var(--color-success)_14%,transparent)] p-3 text-[0.9375rem] leading-relaxed" data-testid="sequence-step-bubble" title={t('automation.sequence.sampleHint')}>
          <p className="whitespace-pre-wrap break-words">{text}</p>
        </div>
        <button type="button" disabled={!changed || busy || unknown.length > 0} data-testid="sequence-steps-save"
          onClick={() => onSave(steps.map((value) => value.trim() || null))}
          className="pressable inline-flex h-9 items-center gap-1.5 rounded-full bg-[var(--brand)] px-3.5 text-[0.875rem] font-semibold text-[var(--brand-ink)] disabled:opacity-40">
          <Check className="size-4" aria-hidden />{t('automation.sequence.apply')}
        </button>
      </CardBody>
    </Card>
  )
}

/**
 * The follow-up sequence in a few chips: pace, attempts, working hours, on or off. Below it, what is running and
 * what was stopped and why, with a safe "try again" on a run that got stuck.
 */
export function ContactSequencePanel() {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()

  const [editGaps, setEditGaps] = useState(false)
  const sequence = useQuery({ queryKey: ['contact-sequence'], queryFn: fetchSequence })
  const runs = useQuery({ queryKey: ['contact-sequence-runs'], queryFn: () => fetchSequenceRuns() })

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['contact-sequence'] })
    void queryClient.invalidateQueries({ queryKey: ['contact-sequence-runs'] })
  }

  const save = useMutation({
    mutationFn: saveSequence,
    onSuccess: () => { refresh(); toast(t('automation.sequence.saved'), 'success') },
    onError: (error) => toast(translateError(error), 'error'),
  })
  const retry = useMutation({
    mutationFn: retrySequenceRun,
    onSuccess: () => { refresh(); toast(t('automation.sequence.retried'), 'success') },
    onError: (error) => toast(translateError(error), 'error'),
  })

  if (!sequence.data) return <PendingBlock className="h-48" failed={sequence.isError} onRetry={() => void sequence.refetch()} />

  const { sequence: s, stats } = sequence.data
  const pace = paceOf(s.gaps)
  const showGaps = editGaps || pace === 'custom'
  const yesNo = [{ key: 'yes', label: t('automation.sequence.yes') }, { key: 'no', label: t('automation.sequence.no') }]

  return (
    <div className="space-y-4" data-testid="sequence-panel">
      <Card>
        <CardBody className="space-y-3">
          <div>
            <h3 className="text-[1.0625rem] font-bold">{t('automation.sequence.title')}</h3>
            <p className="t-caption">{t('automation.sequence.hint')}</p>
          </div>
          <OptionChips label={t('automation.sequence.title')} testId="sequence-enabled" value={s.is_enabled ? 'on' : 'off'}
            onChange={(key) => save.mutate({ is_enabled: key === 'on' })}
            options={[{ key: 'on', label: t('automation.sequence.on') }, { key: 'off', label: t('automation.sequence.off') }]} />
          <DurationField label={t('automation.sequence.firstDue')} testId="sequence-first" value={s.first_due_minutes} presets={FIRST_PRESETS} limits={s.limits.first_due} busy={save.isPending}
            onCommit={(minutes) => save.mutate({ first_due_minutes: minutes })} />
          <OptionChips label={t('automation.sequence.pace')} testId="sequence-pace" value={showGaps ? 'custom' : pace}
            onChange={(key) => {
              if (key === 'custom') { setEditGaps(true); return }
              setEditGaps(false)
              if (PACES[key]) save.mutate({ gaps: PACES[key] })
            }}
            options={[...Object.keys(PACES), 'custom'].map((key) => ({ key, label: t(`automation.sequence.${key}`) }))} />
          {showGaps && <GapsEditor key={s.gaps.join()} sequence={s} busy={save.isPending} onSave={(gaps) => save.mutate({ gaps })} />}
          <OptionChips label={t('automation.sequence.attempts')} testId="sequence-attempts" value={String(s.max_attempts)}
            onChange={(key) => save.mutate({ max_attempts: Number(key) })}
            options={[...new Set([3, 5, 7, s.max_attempts])].toSorted((a, b) => a - b).map((n) => ({ key: String(n), label: String(n) }))} />
          <OptionChips label={t('automation.sequence.hours')} testId="sequence-hours" value={s.working_hours_only ? 'yes' : 'no'}
            onChange={(key) => save.mutate({ working_hours_only: key === 'yes' })} options={yesNo} />
        </CardBody>
      </Card>

      <MessageCard key={`${s.message_template}|${s.opt_out_footer}`} sequence={s} busy={save.isPending} onSave={(patch) => save.mutate(patch)} />

      <StepMessagesCard key={`${s.max_attempts}|${(s.step_messages ?? []).join('¦')}|${s.message_template}`} sequence={s} busy={save.isPending} onSave={(steps) => save.mutate({ step_messages: steps })} />

      <div className="flex flex-wrap gap-2" data-testid="sequence-stats">
        {STATUSES.map((status) => (
          <span key={status} className="rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.8125rem] font-medium">
            {t(`automation.sequence.${status}`)} <b className="tabular-nums">{stats[status] ?? 0}</b>
          </span>
        ))}
      </div>

      <section className="space-y-2">
        <h3 className="text-[1.0625rem] font-bold">{t('automation.sequence.runs')}</h3>
        {!runs.data ? <PendingBlock className="h-24" failed={runs.isError} onRetry={() => void runs.refetch()} />
          : runs.data.runs.length === 0 ? <p className="t-caption" data-testid="sequence-empty">{t('automation.sequence.empty')}</p>
            : runs.data.runs.map((run) => (
              <Card key={run.id}>
                <CardBody className="flex flex-wrap items-center gap-2" data-testid="sequence-run">
                  <span className="min-w-0 flex-1 truncate font-semibold">{run.lead.name ?? '—'}</span>
                  <span className={cn('rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium', run.status === 'failed' ? 'bg-[color-mix(in_srgb,var(--color-danger,#c62828)_14%,transparent)]' : 'bg-[var(--color-chrome-fill)]')}>
                    {t(`automation.sequence.${run.status}`)}
                  </span>
                  <span className="t-caption tabular-nums">{t('automation.sequence.attemptsOf', { n: run.attempts, max: s.max_attempts })}</span>
                  {run.stop_reason && <span className="t-caption">{t(`automation.sequence.reason.${run.stop_reason}`, { defaultValue: run.stop_reason })}</span>}
                  {run.status === 'active' && run.next_due_at && <span className="t-caption">{t('automation.sequence.next')} {formatRelative(run.next_due_at)}</span>}
                  {run.status === 'failed' && (
                    <button type="button" title={t('automation.sequence.retry')} aria-label={t('automation.sequence.retry')} disabled={retry.isPending}
                      onClick={() => retry.mutate(run.id)} className="pressable grid size-9 place-items-center rounded-full bg-[var(--color-chrome-fill)]" data-testid="sequence-retry">
                      <RotateCcw className="size-4" aria-hidden />
                    </button>
                  )}
                </CardBody>
              </Card>
            ))}
      </section>
    </div>
  )
}
