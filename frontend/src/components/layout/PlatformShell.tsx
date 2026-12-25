import { useState } from 'react'
import { NavLink, Outlet } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { PageHeaderSlotProvider } from '@/components/ui/PageHeader'
import { BrandLockup } from '@/components/brand'
import { HOME } from '@/lib/routes'
import { AccountMenu, NotificationBell } from '@/components/layout/HeaderControls'
import { cn } from '@/lib/cn'
import { useNavigation } from './navigation'

/**
 * The owner's console frame — its own shell, not the workspace's with fewer items.
 *
 * Nothing of a tenant is in it: no company or project switcher, no lead search, no add-lead action, no rail, no tenant
 * tab bar, no live lead feed. One dark bar says in words and colour that this is the platform (one wrong click here
 * touches every customer), holds the console's few destinations as pills (they wrap under the brand on a phone, so
 * nothing needs a drawer), and carries the same bell and account menu the workspaces use.
 */
export function PlatformShell() {
  const { t } = useTranslation()
  const { all } = useNavigation()
  const [titleSlot, setTitleSlot] = useState<HTMLElement | null>(null)

  return (
    <div className="app-outer min-h-dvh bg-[var(--color-outer)] p-0 sm:p-3 lg:p-5 print:bg-white print:p-0" data-console="platform" data-testid="platform-shell">
      <div className="app-frame mx-auto flex min-h-dvh w-full max-w-[112rem] flex-col gap-4 bg-[var(--color-canvas)] p-2 sm:min-h-[calc(100dvh-1.5rem)] sm:rounded-[var(--radius-frame)] sm:p-3 lg:min-h-[calc(100dvh-2.5rem)] lg:p-4 print:min-h-0 print:p-0">
        <header
          className="app-bar sticky top-0 z-20 -mx-2 -mt-2 flex flex-wrap items-center gap-x-3 gap-y-2 bg-[var(--color-surface)] px-3 py-2 shadow-[0_1px_0_var(--color-line)] sm:top-3 sm:mx-0 sm:mt-0 sm:rounded-[var(--radius-panel)] sm:border sm:border-[var(--color-line)] sm:shadow-[var(--shadow-card)] lg:px-4 print:hidden"
          data-testid="app-header"
        >
          <BrandLockup to={HOME} size="md" variant="reverse" onDark />
          <span className="rounded-full bg-[var(--chrome-2)] px-3 py-1 text-[0.875rem] font-medium text-[var(--chrome-ink)]" data-testid="console-badge">
            {t('nav.platformConsole')}
          </span>

          <nav aria-label={t('nav.primary')} className="order-last flex w-full items-center gap-1 overflow-hidden rounded-[var(--radius-pill)] bg-[var(--color-chrome-fill)] p-1 sm:order-none sm:ms-2 sm:w-auto" data-testid="platform-nav">
            {all.map(({ to, labelKey, Icon }) => (
              <NavLink key={to} to={to} className={({ isActive }) => cn('nav-pill inline-flex min-w-0 items-center gap-1.5', isActive && 'nav-pill-active')}>
                <Icon className="size-4 shrink-0" aria-hidden />
                <span className="truncate">{t(labelKey)}</span>
              </NavLink>
            ))}
          </nav>

          <div className="flex-1" />
          <NotificationBell />
          <AccountMenu />
        </header>

        <div ref={setTitleSlot} className="empty:hidden" data-testid="page-header-slot" />

        <main className="min-w-0 flex-1">
          <PageHeaderSlotProvider value={titleSlot}>
            <Outlet />
          </PageHeaderSlotProvider>
        </main>
      </div>
    </div>
  )
}
