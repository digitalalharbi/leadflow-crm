import { ShieldCheck } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Modal } from '@/components/ui'
import { DryRunPanel } from '@/components/automation/DryRunPanel'
import { LiveMatch } from '@/components/automation/LiveMatch'
import { RuleFlowBoard } from '@/components/automation/RuleFlowBoard'
import { SCHEDULE_TRIGGER, type AutomationRule } from '@/features/automation'

/**
 * Switching a rule ON goes through here: who it would reach right now, the rule drawn as its board, and a
 * dry run on one lead of your choice. Nothing is sent from this sheet; the rule starts only on the last button.
 * Switching OFF never asks.
 */
export function EnableSheet({ rule, busy, onCancel, onEnable }: { rule: AutomationRule | null; busy: boolean; onCancel: () => void; onEnable: (rule: AutomationRule) => void }) {
  const { t } = useTranslation()

  return (
    <Modal
      open={rule !== null}
      onClose={onCancel}
      size="lg"
      title={t('automation.designer.enableTitle', { name: rule?.name ?? '' })}
      footer={
        <>
          <Button variant="ghost" onClick={onCancel}>{t('common.cancel')}</Button>
          <Button loading={busy} onClick={() => rule && onEnable(rule)} data-testid="enable-confirm">{t('automation.designer.enableNow')}</Button>
        </>
      }
    >
      {rule && (
        <div className="space-y-4" data-testid="enable-sheet">
          <LiveMatch key={rule.id} conditions={rule.conditions} match={rule.condition_match ?? 'all'} ruleId={rule.id} testId="enable-match" />
          <RuleFlowBoard rule={rule} testId="enable-board" />
          {rule.trigger !== SCHEDULE_TRIGGER && <DryRunPanel rule={rule} />}
          <p className="flex items-center gap-1.5 text-[0.8125rem] text-[var(--color-ink-muted)]" title={t('automation.designer.approvalHint')}>
            <ShieldCheck className="size-4 shrink-0 text-[var(--brand)]" aria-hidden />
            <span className="sr-only">{t('automation.designer.approvalHint')}</span>
          </p>
        </div>
      )}
    </Modal>
  )
}
