import { useTranslation } from 'react-i18next'
import { Card, CardBody, CardHeader, CompactList, CompactRow } from '@/components/ui'
import type { Lead } from '@/types/api'

/**
 * What the customer answered on the form, in the workspace's own words: whatever the business asked, one row per question.
 * A lead that came with no answers has no card at all — an empty box says nothing the page does not.
 */
export function FormAnswers({ lead }: { lead: Pick<Lead, 'custom_fields'> }) {
  const { t } = useTranslation()
  const answered = (lead.custom_fields ?? []).filter((f) => f.value !== null && f.value !== '')

  if (answered.length === 0) return null

  return (
    <Card data-testid="form-answers-card">
      <CardHeader title={t('leads.formAnswers')} />
      <CardBody className="p-0">
        <CompactList className="border-0">
          {answered.map((f) => (
            <CompactRow key={f.key} testId={`form-answer-${f.key}`} title={f.value ?? '—'} subtitle={f.label} />
          ))}
        </CompactList>
      </CardBody>
    </Card>
  )
}
