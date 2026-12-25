import { useMemo, useState, type ReactNode } from 'react'
import { MailPlus, Search } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilterChips, OptionChips } from '@/components/boards/FilterChips'
import { Badge } from '@/components/ui'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

export interface TeamMember {
  id: string
  name: string
  email: string
  roleKey: string
  roleLabel: string
  active: boolean
  isYou: boolean
  leads: number | null
  qualified: number | null
  won: number | null
  lastSeen: string | null
  actions?: ReactNode
}

/** A person who was invited and has not joined: shown on the board beside the team, not in a list of its own. */
export interface TeamInvitation {
  id: string
  email: string
  name: string | null
  roleKey: string
  roleLabel: string
  expired: boolean
  note: string
  actions?: ReactNode
}

type SortKey = 'leads' | 'won' | 'name'

/** Two letters of a name for the avatar mark; never the whole name. */
function initials(name: string): string {
  const parts = name.trim().split(/\s+/).filter(Boolean)
  return (parts.length > 1 ? parts[0][0] + parts[1][0] : (parts[0] ?? '').slice(0, 2)).toUpperCase()
}

/** A steady colour per person from the name, so the same person always has the same mark. */
function markColor(name: string): string {
  let h = 0
  for (const c of name) h = (h * 31 + c.charCodeAt(0)) % 360
  return `hsl(${h} 45% 42%)`
}

/**
 * The team as one board: search, role and status chips, a sort, and a card per person that fills
 * the row. Each card carries a leads → qualified → won bar, so the figures read as a shape. A
 * figure that was not measured is a dash, never a zero.
 */
export function TeamBoard({ members, language, invitations = [] }: { members: TeamMember[]; language: string; invitations?: TeamInvitation[] }) {
  const { t } = useTranslation()
  const [query, setQuery] = useState('')
  const [role, setRole] = useState('')
  const [status, setStatus] = useState('')
  const [sort, setSort] = useState<SortKey>('leads')

  const roles = useMemo(() => {
    const seen = new Map<string, string>()
    for (const m of [...members, ...invitations]) if (!seen.has(m.roleKey)) seen.set(m.roleKey, m.roleLabel)
    return [...seen].map(([key, label]) => ({ key, label }))
  }, [members, invitations])

  const shown = useMemo(() => {
    const q = query.trim().toLowerCase()
    const list = members.filter((m) =>
      (!q || m.name.toLowerCase().includes(q) || m.email.toLowerCase().includes(q))
      && (!role || m.roleKey === role)
      && (!status || (status !== 'invited' && (status === 'active') === m.active)))
    const by = (m: TeamMember) => (sort === 'won' ? m.won : m.leads) ?? -1
    return sort === 'name' ? list.toSorted((a, b) => a.name.localeCompare(b.name, language)) : list.toSorted((a, b) => by(b) - by(a))
  }, [members, query, role, status, sort, language])

  const shownInvites = useMemo(() => {
    const q = query.trim().toLowerCase()

    return invitations.filter((i) => (status === '' || status === 'invited')
      && (!q || i.email.toLowerCase().includes(q) || (i.name ?? '').toLowerCase().includes(q))
      && (!role || i.roleKey === role))
  }, [invitations, query, role, status])

  const peak = Math.max(1, ...members.map((m) => m.leads ?? 0))
  const num = (n: number | null) => (n === null ? '—' : formatNumber(n, language))

  return (
    <div className="space-y-3" data-testid="team-board">
      <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
        <div className="relative min-w-48 flex-1">
          <Search aria-hidden className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-[var(--color-ink-subtle)]" />
          <input value={query} onChange={(e) => setQuery(e.target.value)} aria-label={t('common.search')} placeholder={t('common.search')} data-testid="team-search" className="field w-full ps-9" />
        </div>
        {roles.length > 1 && <FilterChips label={t('users.role')} options={roles} value={role} onChange={setRole} allLabel={t('common.all')} testId="team-role" />}
        <FilterChips label={t('common.status')} options={[
          { key: 'active', label: `${t('common.active')} · ${members.filter((m) => m.active).length}` },
          { key: 'inactive', label: `${t('common.inactive')} · ${members.filter((m) => !m.active).length}` },
          ...(invitations.length > 0 ? [{ key: 'invited', label: `${t('users.invited')} · ${invitations.length}` }] : []),
        ]} value={status} onChange={setStatus} allLabel={t('common.all')} testId="team-status" />
        <div className="flex items-center gap-1.5">
          <span className="t-caption shrink-0">{t('users.sortBy')}</span>
          <OptionChips label={t('users.sortBy')} value={sort} onChange={(k) => setSort(k as SortKey)} testId="team-sort"
            options={[{ key: 'leads', label: t('users.leadsAssigned') }, { key: 'won', label: t('campaignQuality.won') }, { key: 'name', label: t('users.name') }]} />
        </div>
      </div>

      {shown.length === 0 && shownInvites.length === 0 ? (
        <p className="py-8 text-center text-[var(--color-ink-subtle)]">{t('common.noResults')}</p>
      ) : (
        <ul className="grid grid-cols-[repeat(auto-fill,minmax(min(100%,17rem),1fr))] gap-3">
          {shown.map((m) => {
            const pct = (n: number | null) => (n === null || peak === 0 ? 0 : Math.min(100, (n / peak) * 100))
            return (
              <li key={m.id} data-testid={`team-card-${m.id}`} className={cn('flex min-w-0 flex-col gap-3 rounded-2xl border border-[var(--color-line)] bg-[var(--color-surface)] p-3.5', !m.active && 'opacity-70')}>
                <div className="flex min-w-0 items-center gap-3">
                  <span aria-hidden className="grid size-10 shrink-0 place-items-center rounded-full text-[0.875rem] font-bold text-white" style={{ background: markColor(m.name) }}>{initials(m.name)}</span>
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-semibold" title={m.name}>
                      {m.name}{m.isYou && <span className="t-caption ms-2 font-normal">({t('nav.profile')})</span>}
                    </p>
                    <p className="t-caption truncate" title={m.email}><bdi dir="ltr">{m.email}</bdi></p>
                  </div>
                  <Badge tone={m.active ? 'success' : 'neutral'}>{m.active ? t('common.active') : t('common.inactive')}</Badge>
                </div>
                <div className="flex flex-wrap items-center gap-1.5">
                  <span className="max-w-full truncate rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]" title={m.roleLabel}>{m.roleLabel}</span>
                  <span className="t-caption ms-auto">{m.lastSeen ?? '—'}</span>
                </div>
                <div className="space-y-1.5" aria-label={`${t('users.leadsAssigned')} ${num(m.leads)}`}>
                  {([['leads', m.leads, 'var(--brand)'], ['qualified', m.qualified, 'var(--color-status-qualified, var(--brand))'], ['won', m.won, 'var(--color-status-won)']] as const).map(([k, v, color]) => (
                    <div key={k} className="flex items-center gap-2" title={k === 'leads' ? t('users.leadsAssigned') : k === 'qualified' ? t('campaignQuality.qualified') : t('campaignQuality.won')}>
                      <span className="t-caption w-16 shrink-0 truncate">{k === 'leads' ? t('users.leadsAssigned') : k === 'qualified' ? t('campaignQuality.qualified') : t('campaignQuality.won')}</span>
                      <span className="h-1.5 min-w-0 flex-1 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]">
                        <span className="block h-full rounded-full" style={{ width: `${pct(v)}%`, background: color }} />
                      </span>
                      <span className="tabular w-9 shrink-0 text-end text-[0.875rem] font-medium">{num(v)}</span>
                    </div>
                  ))}
                </div>
                {m.actions && <div className="mt-auto flex items-center justify-end gap-1 border-t border-[var(--color-line)] pt-2">{m.actions}</div>}
              </li>
            )
          })}
          {shownInvites.map((i) => (
            <li key={i.id} data-testid={`invitation-${i.email}`} className={cn('flex min-w-0 flex-col gap-3 rounded-2xl border border-dashed border-[var(--color-border-strong)] bg-[var(--color-surface)] p-3.5', i.expired && 'opacity-70')}>
              <div className="flex min-w-0 items-center gap-3">
                <span aria-hidden className="grid size-10 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]"><MailPlus className="size-5" /></span>
                <div className="min-w-0 flex-1">
                  <p className="truncate font-semibold" title={i.name ?? i.email}>{i.name ?? '—'}</p>
                  <p className="t-caption truncate" title={i.email}><bdi dir="ltr">{i.email}</bdi></p>
                </div>
                <Badge tone={i.expired ? 'neutral' : 'info'}>{t('users.invited')}</Badge>
              </div>
              <div className="flex flex-wrap items-center gap-1.5">
                <span className="max-w-full truncate rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]" title={i.roleLabel}>{i.roleLabel}</span>
                <span className="t-caption ms-auto">{i.note}</span>
              </div>
              {i.actions && <div className="mt-auto flex items-center justify-end gap-1 border-t border-[var(--color-line)] pt-2">{i.actions}</div>}
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
