import { useEffect, useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { Check, CheckCircle2, Hourglass, Link2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { AdAccountsChoice } from '@/components/integrations/AdAccountsChoice'
import { ProviderMark } from '@/components/integrations/ProviderMark'
import { ConnectFormDialog } from '@/components/projects/ConnectFormDialog'
import { Button, Drawer, ErrorState, Skeleton } from '@/components/ui'
import { authorizeAdConnection, useAdConnection } from '@/features/adConnections'
import type { AdPlatformKey } from '@/features/campaigns'
import { projectListQuery } from '@/features/leads'
import { LEAD_FORM_PROVIDERS } from '@/features/leadSources'
import { useApiError } from '@/hooks/useApiError'
import { cn } from '@/lib/cn'
import { useUi } from '@/stores/ui'

export const WIZARD_STEPS = ['approve', 'accounts', 'project', 'form', 'done'] as const
export type WizardStep = (typeof WIZARD_STEPS)[number]

/**
 * Connecting an ad platform as five named steps, one screen each, none of them a form of keys:
 * approve on the platform's own page, choose the accounts, choose the project, choose the form and say which answer is which (with a
 * test on a sample before anything is saved), and see that it is on. Where the owner has not registered the platform's app, the first step
 * says the platform is not ready yet and offers nothing to press: a workspace never types a secret and never sees a button that cannot work.
 * Platforms with no lead forms end after the accounts.
 */
export function ConnectWizard({ platform, startAt = 'approve', projectId: initialProject = null, onClose }: { platform: AdPlatformKey; startAt?: WizardStep; projectId?: string | null; onClose: () => void }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const { data, isError, refetch } = useAdConnection(platform)
  const projects = useQuery(projectListQuery)
  const hasForms = (LEAD_FORM_PROVIDERS as readonly string[]).includes(platform)
  const steps = WIZARD_STEPS.filter((s) => hasForms || (s !== 'project' && s !== 'form'))
  const [step, setStep] = useState<WizardStep>(startAt)
  const [projectId, setProjectId] = useState<string>(initialProject ?? '')
  const [activated, setActivated] = useState(false)

  const approved = Boolean(data && data.filled.length > 0 && data.reconnect?.needed !== true)
  const awaitingApp = Boolean(data && data.oauth?.supported && data.app_state === 'missing' && !approved)
  const index = steps.indexOf(step)

  // Back from the platform with the approval in hand: the wizard moves on by itself.
  useEffect(() => { if (step === 'approve' && approved && startAt !== 'approve') setStep('accounts') }, [approved, step, startAt])

  const approve = useMutation({
    mutationFn: () => authorizeAdConnection(platform),
    onSuccess: (result) => window.location.assign(result.url),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const canNext = step === 'approve' ? approved : step === 'project' ? projectId !== '' : step === 'form' ? activated : true
  const go = (to: number) => setStep(steps[Math.min(steps.length - 1, Math.max(0, to))])

  return (
    <Drawer open onClose={onClose} title={t('icmd.wizard.title', { platform: t(`platforms.${platform}`) })} size="md" testId="connect-wizard"
      footer={(
        <>
          <Button variant="ghost" onClick={index > 0 && step !== 'done' ? () => go(index - 1) : onClose} data-testid="wizard-back">{index > 0 && step !== 'done' ? t('common.back') : t('common.cancel')}</Button>
          {step === 'done'
            ? <Button onClick={onClose} data-testid="wizard-finish">{t('icmd.done')}</Button>
            : step === 'form'
              ? <Button variant="outline" onClick={() => go(index + 1)} disabled={!activated} data-testid="wizard-next">{t('common.next')}</Button>
              : <Button onClick={() => go(index + 1)} disabled={!canNext} data-testid="wizard-next">{t('common.next')}</Button>}
        </>
      )}>
      <div className="space-y-4">
        <ol className="flex min-w-0 items-center gap-1" aria-label={t('icmd.wizard.steps')} data-testid="wizard-steps">
          {steps.map((s, i) => (
            <li key={s} title={t(`icmd.wizard.step.${s}`)} className={cn('flex min-w-0 items-center justify-center gap-1.5 rounded-full px-2.5 py-1 text-[0.8125rem] font-semibold', i === index ? 'flex-auto' : 'flex-none sm:flex-1', i === index ? 'bg-[var(--brand-soft)] text-[var(--brand)]' : i < index ? 'text-[var(--color-success)]' : 'text-[var(--color-ink-subtle)]')} aria-current={i === index ? 'step' : undefined} data-step={s}>
              {i < index ? <Check className="size-3.5 shrink-0" aria-hidden /> : <span className="tabular-nums">{i + 1}</span>}
              <span className={cn('truncate', i !== index && 'sr-only sm:not-sr-only')}>{t(`icmd.wizard.step.${s}`)}</span>
            </li>
          ))}
        </ol>

        {isError && <ErrorState message={t('errors.unknown')} onRetry={() => void refetch()} />}
        {!data && !isError && <Skeleton className="h-32" />}

        {data && step === 'approve' && (
          <div className="flex flex-col items-center gap-3 rounded-[var(--radius-card)] bg-[var(--color-surface-muted)] p-5 text-center" data-testid="wizard-approve">
            <ProviderMark provider={platform} />
            {awaitingApp ? (
              <p className="flex flex-col items-center gap-1.5 text-[0.9375rem] font-semibold text-[var(--color-warning)]" data-testid="wizard-awaiting"><Hourglass className="size-4" aria-hidden />{t('icmd.awaitingReady')}</p>
            ) : approved ? (
              <p className="flex items-center gap-2 text-[0.9375rem] font-semibold text-[var(--color-success)]" data-testid="wizard-approved"><CheckCircle2 className="size-4" aria-hidden />{t('icmd.wizard.approved')}</p>
            ) : (
              <Button icon={<Link2 className="size-4" />} loading={approve.isPending} onClick={() => approve.mutate()} data-testid="wizard-approve-button">
                {data.reconnect?.needed ? t('adConnections.reconnect') : t('adConnections.approve', { platform: t(`platforms.${platform}`) })}
              </Button>
            )}
          </div>
        )}

        {data && step === 'accounts' && <AdAccountsChoice platform={platform} />}

        {step === 'project' && (
          <div className="space-y-2" data-testid="wizard-project">
            {projects.isLoading && <Skeleton className="h-12" />}
            {projects.isError && <ErrorState message={t('errors.unknown')} onRetry={() => void projects.refetch()} />}
            <OptionChips label={t('icmd.wizard.step.project')} value={projectId} onChange={(id) => { setProjectId(id); setActivated(false) }} testId="wizard-project-choice"
              options={(projects.data ?? []).map((p) => ({ key: p.id, label: p.name }))} />
          </div>
        )}

        {step === 'form' && projectId !== '' && (
          <div data-testid="wizard-form">
            <ConnectFormDialog key={projectId} embedded lockProvider projectId={projectId} initial={{ provider: platform, form_ref: '' }} onClose={() => { setActivated(true); setStep('done') }} />
          </div>
        )}

        {step === 'done' && (
          <div className="flex flex-col items-center gap-2 rounded-[var(--radius-card)] bg-[color-mix(in_srgb,var(--color-success)_10%,transparent)] p-5 text-center" data-testid="wizard-done">
            <CheckCircle2 className="size-8 text-[var(--color-success)]" aria-hidden />
            <p className="text-[1rem] font-bold">{hasForms ? t('icmd.wizard.enabled') : t('icmd.wizard.connected')}</p>
          </div>
        )}
      </div>
    </Drawer>
  )
}
