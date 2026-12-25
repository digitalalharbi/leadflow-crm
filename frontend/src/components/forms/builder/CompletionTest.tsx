import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { FlaskConical } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Button, Input, MetricPill, Modal, StatusMark } from '@/components/ui'
import { dryRunForm, type FormField } from '@/features/hub'
import { askedFields } from '@/lib/formState'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

/**
 * The completion test: type what a visitor would type and see what the page would do with it, as it is saved now.
 * Nothing is written — the answer says so — so a manager can try the phone written five ways without making a lead.
 */
export function CompletionTest({ formId, fields, consentRequired, disabled }: { formId: string; fields: FormField[]; consentRequired: boolean; disabled?: boolean }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [open, setOpen] = useState(false)
  const [answers, setAnswers] = useState<Record<string, string>>({})
  const [consent, setConsent] = useState(false)
  const asked = askedFields({ fields }).filter((f) => f.type !== 'consent')

  const run = useMutation({ mutationFn: () => dryRunForm(formId, answers, consent), onError: (caught) => toast(translateError(caught), 'error') })
  const r = run.data

  return (
    <>
      <Button size="sm" variant="secondary" icon={<FlaskConical className="size-4" />} disabled={disabled} onClick={() => setOpen(true)} data-testid="completion-test-open" title={disabled ? t('hub.builder.test.saveFirst') : undefined}>{t('hub.builder.test.open')}</Button>
      <Modal open={open} onClose={() => setOpen(false)} title={t('hub.builder.test.title')}
        footer={<Button onClick={() => run.mutate()} loading={run.isPending} data-testid="completion-test-run">{t('hub.builder.test.run')}</Button>}>
        <div className="space-y-3" data-testid="completion-test">
          {asked.map((f) => (
            f.options && f.options.length > 0 && ['select', 'radio'].includes(f.type)
              ? (
                <div key={f.key}>
                  <span className="t-caption mb-1 block">{f.label}</span>
                  <OptionChips label={f.label} testId={`test-${f.key}`} value={answers[f.key] ?? ''} onChange={(v) => setAnswers((a) => ({ ...a, [f.key]: v }))} options={f.options.map((o) => ({ key: o.value, label: o.label }))} />
                </div>
              )
              : <Input key={f.key} label={f.label} dir={f.type === 'phone' || f.type === 'email' ? 'ltr' : undefined} value={answers[f.key] ?? ''} onChange={(e) => setAnswers((a) => ({ ...a, [f.key]: e.target.value }))} error={r?.errors?.[f.key] ? t(`hub.forms.error.${r.errors[f.key]}`, { defaultValue: r.errors[f.key] }) : undefined} data-testid={`test-${f.key}`} />
          ))}
          {consentRequired && (
            <label className="flex items-center gap-2 text-[0.9375rem]">
              <input type="checkbox" checked={consent} onChange={(e) => setConsent(e.target.checked)} data-testid="test-consent" />
              {t('hub.builder.test.consent')}
            </label>
          )}
          {r && (
            <div className="flex flex-wrap items-center gap-1.5 rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] p-2" data-testid="completion-result" data-ok={r.ok}>
              <StatusMark tone={r.ok ? 'good' : 'bad'} label={r.ok ? t('hub.builder.test.passed') : t('hub.builder.test.failed')} />
              <b>{r.ok ? t('hub.builder.test.passed') : t('hub.builder.test.failed')}</b>
              {r.ok && r.lead && (
                <>
                  <MetricPill label={t('hub.builder.test.phone')} value={r.lead.phone} testId="test-phone" />
                  <MetricPill label={t('tracking.project')} value={r.lead.project} />
                  <MetricPill tone={r.would_rejoin ? 'warn' : 'good'} label={t('hub.builder.test.person')} value={r.would_rejoin ? t('hub.builder.test.rejoin') : t('hub.builder.test.new')} testId="test-rejoin" />
                </>
              )}
              {r.errors?.consent && <MetricPill tone="bad" label={t('hub.builder.test.consent')} value="—" />}
              <MetricPill label={t('hub.builder.test.written')} value={t('hub.builder.test.none')} testId="test-written" />
            </div>
          )}
        </div>
      </Modal>
    </>
  )
}
