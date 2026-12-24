import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards'
import { DECISION_SURFACES, type DecisionFilters, type DecisionSurface } from '@/features/decision'
import { DecisionSurfaceView } from './DecisionBoards'

/** The decision surfaces behind one row of chips: command centre, marketing, sales, team, WhatsApp, data health. */
export function DecisionTab({ filters, initial = 'command' }: { filters: DecisionFilters; initial?: DecisionSurface }) {
  const { t } = useTranslation()
  const [surface, setSurface] = useState<DecisionSurface>(initial)

  return (
    <div className="space-y-3" data-testid="decision-tab">
      <OptionChips label={t('decision.surface')} testId="decision-surface" value={surface} onChange={(k) => setSurface(k as DecisionSurface)} options={DECISION_SURFACES.map((k) => ({ key: k, label: t(`decision.surfaces.${k}`) }))} />
      <DecisionSurfaceView surface={surface} filters={filters} />
    </div>
  )
}
