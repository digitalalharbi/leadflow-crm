import { Link } from 'react-router-dom'
import { Plus } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { HOME } from '@/lib/routes'
import { CommandPalette } from '@/components/layout/CommandPalette'
import { CompanySwitcher } from '@/components/company/CompanySwitcher'
import { ProjectSwitcher } from '@/components/project/ProjectSwitcher'
import { BrandLockup } from '@/components/brand'
import { buttonClasses } from '@/components/ui/Button'
import { AccountMenu, NotificationBell } from '@/components/layout/HeaderControls'
import { can, useAuth } from '@/stores/auth'

/**
 * A workspace's header: short on purpose. It holds only what stays true on every screen — the brand, the context
 * (company and project), search, the one primary action, the bell and the account. The destinations are not repeated
 * here: the rail (laptop) and the tab bar (phone) own them, so one place is named one way. The owner's console has
 * its own bar (`PlatformShell`).
 */
export function Topbar() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const isSuperAdmin = useAuth((s) => s.isSuperAdmin)
  const canAdd = !isSuperAdmin && can.has(user, 'leads.create')

  return (
    <header
      className="app-bar sticky top-0 min-w-0 sm:max-w-full z-20 -mx-2 -mt-2 flex h-14 items-center gap-1 min-[360px]:gap-2 bg-[var(--color-surface)] px-3 shadow-[0_1px_0_var(--color-line)] sm:top-3 sm:mx-0 sm:mt-0 sm:gap-3 sm:rounded-[var(--radius-pill)] sm:border sm:border-[var(--color-line)] sm:shadow-[var(--shadow-card)] lg:h-[4.25rem] lg:px-4 print:hidden"
      data-testid="app-header"
    >
      <BrandLockup to={HOME} size="md" variant="auto" />

      <div className="min-w-0 flex-1" />

      {/* Holding → company → project: what every screen below is about. */}
      <div className="flex min-w-0 shrink items-center gap-1.5">
        <CompanySwitcher />
        <ProjectSwitcher />
      </div>

      {/* The one control used more than once a day; it answers to ⌘K anyway. */}
      <CommandPalette />

      {canAdd && (
        <Link to={`/leads?new=${Date.now()}`} data-testid="topbar-add-lead" className={buttonClasses('primary', 'sm', 'hidden shrink-0 lg:inline-flex')} aria-label={t('leads.addLead')} title={t('leads.addLead')}>
          <Plus className="size-4" aria-hidden />
          <span className="hidden xl:inline">{t('leads.addLead')}</span>
        </Link>
      )}

      <NotificationBell />
      <AccountMenu />
    </header>
  )
}
