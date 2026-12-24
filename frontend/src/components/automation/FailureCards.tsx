import { Info, KeyRound, Settings2, UserRound } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { BoardCard, BoardGrid, Card, CardBody } from '@/components/ui'
import type { Tone } from '@/components/visual/tones'
import type { Actor, Reason, ReasonKind } from '@/features/messaging'

const ACTOR_ICON: Record<Actor, LucideIcon> = { owner: KeyRound, admin: Settings2, rep: UserRound, none: Info }
const FIX_LINK: Partial<Record<Reason, string>> = {
  whatsapp_not_connected: '/integrations',
  template_not_approved: '/emails?tab=library',
  no_project_files: '/projects',
  window_closed: '/emails?tab=library',
}

export interface FailureRow { group: Reason; kind: ReasonKind; actor: Actor; count: number }

/**
 * Why steps failed, one card each: what happened, then what is required and whose move it is, in the state's colour.
 * A set-up gap reads amber, a real delivery failure red, a customer's own choice neutral. The foot opens the steps.
 */
export function FailureCards({ rows, rtl, onDrill }: { rows: FailureRow[]; rtl: boolean; onDrill: (group: string) => void }) {
  const { t } = useTranslation()
  const total = rows.reduce((sum, row) => sum + row.count, 0)

  return (
    <Card data-testid="automation-failure-reasons">
      <CardBody className="space-y-2">
        <h2 className="t-card-title">{t('messaging.whyFailed')}</h2>
        <BoardGrid testId="automation-failure-grid">
          {rows.map((row) => {
            const Icon = ACTOR_ICON[row.actor]
            const tone: Tone = row.kind === 'setup' ? 'warn' : row.kind === 'consent' ? 'neutral' : 'bad'
            const link = FIX_LINK[row.group]

            return (
              <BoardCard
                key={row.group}
                testId={`failure-reason-${row.group}`}
                title={t(`messaging.reason.${row.group}`)}
                figure={row.count}
                tone={tone}
                rtl={rtl}
                share={total > 0 ? (row.count / total) * 100 : null}
                what={t(`messaging.kind.${row.kind}`, { defaultValue: t(`messaging.reason.${row.group}`) })}
                decision={t(`messaging.fix.${row.group}`)}
                decisionIcon={Icon}
                meta={t(`messaging.actor.${row.actor}`)}
                foot={(
                  <>
                    <button type="button" onClick={() => onDrill(row.group)} className="underline-offset-2 hover:underline" data-testid={`drill-${row.group}`}>{t('automation.failureSteps')}</button>
                    {link && row.actor !== 'owner' && <Link to={link} className="text-[var(--brand)] underline-offset-2 hover:underline">{t('automation.failureFix')}</Link>}
                  </>
                )}
              />
            )
          })}
        </BoardGrid>
      </CardBody>
    </Card>
  )
}
