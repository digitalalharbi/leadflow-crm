import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { Lock } from 'lucide-react'
import { EmptyState } from '@/components/ui'
import { routeTitleKey } from '@/lib/routeTitle'

/**
 * A screen this role has not been given, reached by its address or an old link: not a silent jump to
 * another page and not a wall of refused requests. It says in one line that the screen is outside the
 * role, and where this person can go instead. Nothing here asks the server for anything.
 */
export function RouteBlocked({ from, to }: { from: string; to: string }) {
  const { t } = useTranslation()
  const key = routeTitleKey(to)
  const place = key ? t(key) : t('nav.settings')

  return (
    <div data-testid="route-blocked" data-from={from} data-to={to}>
      <EmptyState
        icon={<Lock className="size-6" aria-hidden />}
        title={t('blocked.title')}
        body={t('blocked.body', { place })}
        actions={<Link to={to} replace className="pressable inline-flex min-h-10 items-center rounded-[var(--radius-control)] bg-[var(--color-brand)] px-4 text-sm font-medium text-white" data-testid="route-blocked-go">{t('blocked.go', { place })}</Link>}
      />
    </div>
  )
}
