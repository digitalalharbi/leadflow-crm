import { CalendarX2, Building2, UserRound, Users } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button } from '@/components/ui'
import { formatDateTime } from '@/lib/format'
import { useAuth, can } from '@/stores/auth'
import type { VisitConflict, VisitConflictKind } from '@/features/visits'

const ICON: Record<VisitConflictKind, LucideIcon> = { rep: UserRound, unit: Building2, capacity: Users }

/**
 * A booking that collides: what it collides with, as chips with the time, and for someone who sees the
 * whole floor one more press to book anyway. Nothing is explained in a paragraph; the kind is the label.
 */
export function VisitConflictNotice({ conflicts, onOverride, busy }: { conflicts: VisitConflict[]; onOverride: () => void; busy?: boolean }) {
  const { t, i18n } = useTranslation()
  const user = useAuth((s) => s.user)
  const kinds = Array.from(new Set(conflicts.map((c) => c.kind)))

  return (
    <div className="space-y-2 rounded-xl bg-[var(--color-danger-soft)] p-3" role="alert" data-testid="visit-conflict">
      <p className="t-small flex items-center gap-1.5 font-semibold text-[var(--color-danger)]">
        <CalendarX2 className="size-4 shrink-0" aria-hidden />
        {t('visits.conflict.title')}
      </p>
      <ul className="flex flex-wrap gap-1.5">
        {kinds.map((kind) => {
          const Icon = ICON[kind]
          const at = conflicts.find((c) => c.kind === kind)?.at

          return (
            <li key={kind} className="t-caption inline-flex max-w-full items-center gap-1 rounded-full bg-[var(--color-surface)] px-2.5 py-1" data-testid={`visit-conflict-${kind}`}>
              <Icon className="size-3.5 shrink-0" aria-hidden />
              <span className="truncate">{t(`visits.conflict.${kind}`)}</span>
              {at && <span className="tabular-nums" dir="ltr">{formatDateTime(at, i18n.language)}</span>}
            </li>
          )
        })}
      </ul>
      {can.seeAllLeads(user) && (
        <Button size="sm" variant="outline" loading={busy} onClick={onOverride} data-testid="visit-conflict-override">{t('visits.conflict.override')}</Button>
      )}
    </div>
  )
}
