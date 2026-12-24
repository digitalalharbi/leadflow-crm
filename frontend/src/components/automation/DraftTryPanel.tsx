import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { FlaskConical } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { PendingBlock } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { RuleFlowBoard, type BoardRule } from '@/components/automation/RuleFlowBoard'
import { dryRunDraft, type DraftSample } from '@/features/automation'
import { useApiError } from '@/hooks/useApiError'
import { cn } from '@/lib/cn'

const STAGES = ['new', 'contacted', 'qualified'] as const
const PLATFORMS = ['snapchat', 'tiktok', 'meta', 'google', 'landing_page'] as const
const OUTCOMES = ['no_answer', 'call_later', 'interested', 'not_interested'] as const

/**
 * "Try it" before the rule is saved: a pretend lead made of a few chips (stage, platform, has a number, has
 * replied) and, for a rep's-outcome trigger, the outcome just recorded. The server reads nothing real and
 * writes nothing; the rule's own board lights up with which conditions held and what each step would do.
 */
export function DraftTryPanel({ board, payload }: { board: BoardRule; payload: Record<string, unknown> }) {
  const { t } = useTranslation()
  const translateError = useApiError()
  const [sample, setSample] = useState<DraftSample>({ status: 'new', platform: 'snapchat', has_phone: true })
  const [outcome, setOutcome] = useState('')

  const run = useMutation({ mutationFn: () => dryRunDraft(payload, sample, outcome ? { outcome } : {}) })
  const patch = (change: Partial<DraftSample>) => setSample((current) => ({ ...current, ...change }))
  const yesNo = [{ key: 'yes', label: t('common.yes') }, { key: 'no', label: t('common.no') }]

  return (
    <section className="space-y-3" data-testid="draft-try">
      <h3 className="flex items-center gap-2 text-[1.0625rem] font-bold">
        <FlaskConical className="size-4 text-[var(--brand)]" aria-hidden />
        {t('automation.draftTry.title')}
      </h3>

      <OptionChips label={t('automation.draftTry.stage')} testId="draft-stage" value={sample.status ?? 'new'} onChange={(status) => patch({ status })} options={STAGES.map((key) => ({ key, label: t(`status.${key}`, { defaultValue: key }) }))} />
      <OptionChips label={t('automation.draftTry.platform')} testId="draft-platform" value={sample.platform ?? ''} onChange={(platform) => patch({ platform })} options={PLATFORMS.map((key) => ({ key, label: t(`platforms.${key}`, { defaultValue: key }) }))} />
      <OptionChips label={t('automation.draftTry.hasPhone')} testId="draft-phone" value={sample.has_phone === false ? 'no' : 'yes'} onChange={(key) => patch({ has_phone: key === 'yes' })} options={yesNo} />
      <OptionChips label={t('automation.draftTry.replied')} testId="draft-replied" value={sample.has_replied ? 'yes' : 'no'} onChange={(key) => patch({ has_replied: key === 'yes' })} options={yesNo} />
      {board.trigger === 'lead.outcome_recorded' && (
        <OptionChips label={t('automation.draftTry.outcome')} testId="draft-outcome" value={outcome} onChange={setOutcome} options={OUTCOMES.map((key) => ({ key, label: t(`automation.draftTry.o_${key}`) }))} />
      )}

      <button
        type="button"
        onClick={() => run.mutate()}
        disabled={run.isPending}
        className="inline-flex h-10 items-center rounded-full bg-[var(--brand)] px-5 text-[0.9375rem] font-semibold text-[var(--brand-contrast)] disabled:opacity-60"
        data-testid="draft-try-run"
      >
        {t('automation.draftTry.run')}
      </button>

      {run.isPending && <PendingBlock className="h-32" />}
      {run.isError && <p className="t-caption text-[var(--color-danger)]">{translateError(run.error)}</p>}
      {run.data && (
        <div className="space-y-2">
          <p
            className={cn('rounded-full px-3 py-1.5 text-[0.9375rem] font-semibold', run.data.dry_run.matched ? 'bg-[color-mix(in_srgb,var(--color-success)_14%,transparent)] text-[var(--color-success)]' : 'bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] text-[var(--color-danger)]')}
            data-testid="draft-try-verdict"
            data-matched={String(run.data.dry_run.matched)}
          >
            {t(run.data.dry_run.matched ? 'automation.dryRun.matched' : 'automation.dryRun.notMatched')}
          </p>
          <RuleFlowBoard rule={board} run={run.data.dry_run} testId="draft-try-board" />
        </div>
      )}
    </section>
  )
}
