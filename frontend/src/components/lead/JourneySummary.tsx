import { useTranslation } from 'react-i18next'
import { Sparkles } from 'lucide-react'
import { Card, CardBody } from '@/components/ui'
import { useJourney } from '@/features/briefings'

/**
 * Where this customer stands, in numbers read on the server, and a model's two sentences when one is available.
 * Without a model the numbers stand alone and the card says so; nothing here sends or changes anything.
 */
export function JourneySummary({ leadId }: { leadId: string }) {
  const { t } = useTranslation()
  const journey = useJourney(leadId)
  const f = journey.data?.facts

  if (!f) return null
  const ai = journey.data?.ai
  const cell = (key: string, value: number | null, testId: string) => (
    <div className="min-w-0 rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] px-2.5 py-1.5" data-testid={testId}>
      <p className="truncate text-[0.8125rem] text-[var(--color-ink-muted)]">{t(`journeySummary.${key}`)}</p>
      <p className="text-[1.0625rem] font-bold tabular-nums">{value ?? '—'}</p>
    </div>
  )

  return (
    <Card data-testid="journey-summary">
      <CardBody className="space-y-2">
        <h3 className="text-[1rem] font-bold">{t('journeySummary.title')}</h3>
        {ai?.state === 'used' ? (
          <p className="flex flex-wrap items-center gap-2 rounded-[var(--radius-control)] bg-[var(--brand-soft)] p-2 text-[0.9375rem]" data-testid="journey-ai">
            <Sparkles className="size-4 text-[var(--brand)]" aria-hidden />
            <span className="min-w-0 flex-1">{ai.explanation}</span>
            <span className="rounded-full bg-[var(--color-surface)] px-2.5 py-0.5 text-[0.8125rem] font-semibold">{t(`briefings.confidence.${ai.confidence ?? 'low'}`)}</span>
          </p>
        ) : (
          <p className="text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid="journey-no-ai">{t('journeySummary.rulesOnly')}</p>
        )}
        <div className="grid grid-cols-2 gap-2 sm:grid-cols-4 xl:grid-cols-2">
          {cell('age', f.age_days, 'journey-age')}
          {cell('sinceContact', f.days_since_contact, 'journey-since')}
          {cell('out', f.messages_out, 'journey-out')}
          {cell('in', f.messages_in, 'journey-in')}
        </div>
        {!f.has_owner && <p className="text-[0.875rem] font-semibold text-[var(--color-warning)]" data-testid="journey-no-owner">{t('journeySummary.noOwner')}</p>}
      </CardBody>
    </Card>
  )
}
