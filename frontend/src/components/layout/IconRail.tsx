import { NavLink, useNavigate } from 'react-router-dom'
import { LogOut, PanelRightClose, PanelRightOpen } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'
import { useNavigation, type NavItem } from './navigation'

/**
 * The compact vertical navigation: rounded pine capsules of outline icons.
 *
 * Icon-only, so every destination carries its name three ways — an accessible
 * name for screen readers, a tooltip for the pointer, and the same on keyboard
 * focus. The active destination is a filled emerald circle with a white glyph;
 * everything else is a soft-green outline that lightens on hover.
 *
 * Positioned by the layout grid, not by `left`/`right`, so in Arabic it sits at
 * the start edge natively rather than by mirroring.
 */
export function IconRail() {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const logout = useAuth((s) => s.logout)
  const isSuperAdmin = useAuth((s) => s.isSuperAdmin)
  const nav = useNavigation()
  // The console has two destinations and the header already carries both; a
  // rail repeating them is the same link twice. It keeps only the way out.
  const groups = isSuperAdmin ? [] : nav.groups
  const settings = nav.settings
  const expanded = useUi((s) => s.railExpanded)
  const toggleRail = useUi((s) => s.toggleRail)
  const Toggle = expanded ? PanelRightClose : PanelRightOpen
  const capsule = cn('rail-group flex flex-col gap-1 rounded-[var(--radius-panel)] p-1.5', expanded ? 'items-stretch' : 'items-center')

  async function signOut() {
    await logout()
    navigate('/login', { replace: true })
  }

  return (
    <aside
      aria-label={t('nav.menu')}
      className={cn(
        'hidden shrink-0 flex-col gap-2 self-start lg:flex print:hidden',
        // With names it is taller than a laptop screen, so it scrolls on its own and the page does not.
        expanded ? 'rail-expanded sticky top-20 max-h-[calc(100dvh-8.5rem)] w-[12.5rem] overflow-y-auto' : 'w-[3.5rem]',
      )}
      data-testid="icon-rail"
    >
      {groups.map((group, index) => (
        <nav key={index} aria-label={expanded && nav.headings[index] ? t(nav.headings[index]) : undefined} className={capsule}>
          {expanded && nav.headings[index] && <p className="px-3 pb-0.5 pt-1.5 text-[0.75rem] font-semibold text-[var(--chrome-muted)]">{t(nav.headings[index])}</p>}
          {group.map((item) => (
            <RailLink key={item.to} item={item} expanded={expanded} />
          ))}
        </nav>
      ))}

      <div className={capsule}>
        {settings && <RailLink item={settings} expanded={expanded} />}
        <button type="button" onClick={toggleRail} aria-label={t(expanded ? 'nav.collapse' : 'nav.expand')} aria-expanded={expanded} className="rail-item group" data-testid="rail-toggle">
          <Toggle className="size-[1.125rem] shrink-0 ltr:-scale-x-100" aria-hidden />
          {expanded ? <span className="truncate">{t('nav.collapse')}</span> : <span className="rail-tip" role="tooltip">{t('nav.expand')}</span>}
        </button>
        <button
          type="button"
          onClick={signOut}
          aria-label={t('auth.signOut')}
          className="rail-item group"
          data-testid="rail-sign-out"
        >
          <LogOut className="size-[1.125rem] shrink-0" aria-hidden />
          <span className={expanded ? 'truncate' : 'rail-tip'} role={expanded ? undefined : 'tooltip'}>{t('auth.signOut')}</span>
        </button>
      </div>
    </aside>
  )
}

function RailLink({ item, expanded }: { item: NavItem; expanded: boolean }) {
  const { t } = useTranslation()
  const { to, labelKey, Icon, badge } = item

  return (
    <NavLink
      to={to}
      end={to === '/dashboard'}
      aria-label={t(labelKey)}
      className={({ isActive }) => cn('rail-item group', isActive && 'rail-item-active')}
    >
      <Icon className="size-[1.125rem] shrink-0" aria-hidden />
      <span className={expanded ? 'truncate' : 'rail-tip'} role={expanded ? undefined : 'tooltip'}>{t(labelKey)}</span>
      {badge !== undefined && badge > 0 && (
        // At the end of the named row; on the icon's corner when there is only the icon.
        <span className={cn('min-w-4 rounded-full bg-[var(--color-status-lost)] px-1 text-center text-[0.8125rem] font-semibold leading-4 text-white tabular-nums', expanded ? 'ms-auto' : 'absolute -end-0.5 -top-0.5')}>
          {badge > 99 ? '99+' : badge}
        </span>
      )}
    </NavLink>
  )
}
