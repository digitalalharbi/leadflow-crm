import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Circle, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { fetchSetupChecklist } from '@/features/onboarding'
import { can, useAuth } from '@/stores/auth'
import { Card } from '@/components/ui'

/**
 * A short checklist, not a wizard. It disappears for good once everything is
 * done — a setup card that lingers on a finished workspace becomes furniture,
 * and the next thing it says goes unread.
 *
 * Every item is now answered by looking at the data. It used to read a map of
 * stored flags that an endpoint set on request, which meant the card could say
 * "team added" about a workspace with no sales reps in it — and, because
 * nothing ever called that endpoint, in practice it said the same thing
 * forever regardless of what anybody did.
 *
 * A checklist that can be satisfied by pressing Next is one that lies on the
 * day it matters.
 */
export function OnboardingChecklist() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const [dismissed, setDismissed] = useState(false)

  // Managers see it too: somebody being asked why leads are not getting
  // assigned should not need an admin to find out. The server answers this
  // route to whoever may read settings AND the whole workspace, so the screen
  // asks for exactly that: a call it would be refused is never sent.
  const maySee = can.seeAllLeads(user) && can.has(user, 'settings.view')

  const { data } = useQuery({
    queryKey: ['setup-checklist'],
    queryFn: fetchSetupChecklist,
    enabled: maySee,
  })

  if (!maySee || dismissed || !data || data.complete) {
    return null
  }

  return (
    /*
     * Not printed. It is a prompt to go and do something in the product, which
     * on paper is an instruction the reader cannot follow, sitting where a
     * figure should be. The same goes for anything else that only exists to be
     * clicked: mark it `data-print="hide"`.
     */
    <Card className="flex flex-wrap items-center gap-3 px-4 py-3" data-print="hide" data-testid="onboarding-checklist">
      <div className="flex items-center gap-2.5">
        <span
          className="grid size-12 shrink-0 place-items-center rounded-full text-[0.75rem] font-bold tabular"
          style={{ background: `conic-gradient(var(--brand) ${Math.round((data.done / Math.max(1, data.total)) * 360)}deg, var(--color-surface-muted) 0)` }}
          aria-label={`${data.done}/${data.total}`}
        >
          <span className="grid size-9 place-items-center rounded-full bg-[var(--color-surface)]">{data.done}/{data.total}</span>
        </span>
        <h2 className="text-[1rem] font-semibold">{t('onboarding.title')}</h2>
      </div>

      <div className="flex min-w-0 basis-full flex-1 flex-wrap sm:basis-0 gap-1.5">
        {data.steps.filter((step) => !step.done).map((step) => (
          <Link
            key={step.key}
            to={step.where}
            data-testid={`onboarding-step-${step.key}`}
            className="flex min-w-0 max-w-full items-center gap-1.5 rounded-[var(--radius-pill)] border border-[var(--color-border)] px-3 py-1.5 text-[0.875rem] text-[var(--color-ink-muted)] transition-colors hover:border-[var(--brand)] hover:text-[var(--brand)]"
          >
            <Circle className="size-3.5 shrink-0" aria-hidden />
            <span className="min-w-0 truncate">{t(`onboarding.step.${step.key}`)}</span>
            {step.optional && <span className="t-caption shrink-0">({t('onboarding.optional')})</span>}
          </Link>
        ))}
      </div>

      <button
        type="button"
        onClick={() => setDismissed(true)}
        aria-label={t('onboarding.dismiss')}
        className="grid size-7 place-items-center rounded-[var(--radius-control)] text-[var(--color-ink-subtle)] hover:bg-[var(--color-surface-sunken)]"
      >
        <X className="size-4" aria-hidden />
      </button>
    </Card>
  )
}
