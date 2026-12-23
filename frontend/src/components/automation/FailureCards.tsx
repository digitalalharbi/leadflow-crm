import { ArrowLeft, ArrowRight, Info, KeyRound, Settings2, UserRound } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Card, CardBody } from '@/components/ui'
import { cn } from '@/lib/cn'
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
  const Arrow = rtl ? ArrowLeft : ArrowRight
  const total = rows.reduce((sum, row) => sum + row.count, 0)

  return (
    <Card data-testid="automation-failure-reasons">
      <CardBody className="space-y-2">
        <h2 className="t-card-title">{t('messaging.whyFailed')}</h2>
        <div className="grid grid-cols-1 gap-2 md:grid-cols-2 xl:grid-cols-3">
          {rows.map((row) => {
            const Icon = ACTOR_ICON[row.actor]
            const tone = row.kind === 'setup' ? 'var(--color-warning)' : row.kind === 'consent' ? 'var(--color-ink-subtle)' : 'var(--color-danger)'
            const tint = `color-mix(in srgb, ${tone} 12%, transparent)`
            const link = FIX_LINK[row.group]

            return (
              <div key={row.group} className="flex flex-col gap-2 rounded-[var(--radius-card)] border border-[var(--color-line)] p-3" data-testid={`failure-reason-${row.group}`}>
                <div className="flex items-center justify-between gap-2">
                  <span className="t-small min-w-0 truncate font-semibold" title={t(`messaging.reason.${row.group}`)}>{t(`messaging.reason.${row.group}`)}</span>
                  <span className="text-[1.25rem] font-extrabold tabular-nums" style={{ color: tone }}>{row.count}</span>
                </div>
                <div className="h-1 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" aria-hidden>
                  <span className="block h-full rounded-full" style={{ width: `${total > 0 ? Math.max(4, Math.round((row.count / total) * 100)) : 0}%`, background: tone }} />
                </div>
                <div className="grid grid-cols-[1fr_auto_1fr] items-stretch gap-1.5">
                  <div className="rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] p-2 text-[0.8125rem] leading-snug text-[var(--color-ink-muted)]">
                    {t(`messaging.kind.${row.kind}`, { defaultValue: t(`messaging.reason.${row.group}`) })}
                  </div>
                  <Arrow className="size-4 self-center text-[var(--color-ink-subtle)]" aria-hidden />
                  <div className="flex items-start gap-1 rounded-[var(--radius-control)] p-2 text-[0.8125rem] leading-snug" style={{ background: tint }}>
                    <Icon className="mt-0.5 size-3.5 shrink-0" style={{ color: tone }} aria-hidden />
                    <span className="min-w-0">{t(`messaging.fix.${row.group}`)}</span>
                  </div>
                </div>
                <div className={cn('mt-auto flex items-center gap-3 text-[0.8125rem] font-semibold')}>
                  <button type="button" onClick={() => onDrill(row.group)} className="underline-offset-2 hover:underline" data-testid={`drill-${row.group}`}>{t('automation.failureSteps')}</button>
                  {link && row.actor !== 'owner' && <Link to={link} className="text-[var(--brand)] underline-offset-2 hover:underline">{t('automation.failureFix')}</Link>}
                  <span className="ms-auto text-[var(--color-ink-subtle)]">{t(`messaging.actor.${row.actor}`)}</span>
                </div>
              </div>
            )
          })}
        </div>
      </CardBody>
    </Card>
  )
}
