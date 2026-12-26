import { useMemo, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { MailPlus, Search, ArrowUpLeft } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilterChips, OptionChips } from '@/components/boards/FilterChips'
import { Badge, CompactList, CompactRow, MetricStrip } from '@/components/ui'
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
      && (!status || (status === 'orphaned' ? !m.active && (m.leads ?? 0) > 0 : status === 'idle' ? m.active && m.leads === 0 : status === 'active' || status === 'inactive' ? (status === 'active') === m.active : false)))
    const by = (m: TeamMember) => (sort === 'won' ? m.won : m.leads) ?? -1
    return sort === 'name' ? list.toSorted((a, b) => a.name.localeCompare(b.name, language)) : list.toSorted((a, b) => by(b) - by(a))
  }, [members, query, role, status, sort, language])

  const shownInvites = useMemo(() => {
    const q = query.trim().toLowerCase()

    return invitations.filter((i) => (status === '' || status === 'invited' || (status === 'expired' && i.expired))
      && (!q || i.email.toLowerCase().includes(q) || (i.name ?? '').toLowerCase().includes(q))
      && (!role || i.roleKey === role))
  }, [invitations, query, role, status])

  // What needs a person's decision, counted from the same rows the cards show: leads left with a stopped account,
  // active people with nothing assigned, and invitations that ran out.
  const orphaned = members.filter((m) => !m.active && (m.leads ?? 0) > 0)
  const idle = members.filter((m) => m.active && m.leads === 0)
  const expired = invitations.filter((i) => i.expired)
  const totals = members.reduce((acc, m) => ({ leads: acc.leads + (m.leads ?? 0), won: acc.won + (m.won ?? 0), measured: acc.measured || m.leads !== null }), { leads: 0, won: 0, measured: false })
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
          ...(orphaned.length > 0 ? [{ key: 'orphaned', label: `${t('users.orphaned')} · ${orphaned.length}` }] : []),
          ...(idle.length > 0 ? [{ key: 'idle', label: `${t('users.idle')} · ${idle.length}` }] : []),
          ...(expired.length > 0 ? [{ key: 'expired', label: `${t('account.expired')} · ${expired.length}` }] : []),
        ]} value={status} onChange={setStatus} allLabel={t('common.all')} testId="team-status" />
        <div className="flex items-center gap-1.5">
          <span className="t-caption shrink-0">{t('users.sortBy')}</span>
          <OptionChips label={t('users.sortBy')} value={sort} onChange={(k) => setSort(k as SortKey)} testId="team-sort"
            options={[{ key: 'leads', label: t('users.leadsAssigned') }, { key: 'won', label: t('campaignQuality.won') }, { key: 'name', label: t('users.name') }]} />
        </div>
      </div>

      <MetricStrip testId="team-summary" items={[
        { key: 'team-total-people', label: t('users.title'), value: members.length, tone: 'brand' },
        { key: 'team-total-leads', label: t('users.leadsAssigned'), value: totals.measured ? formatNumber(totals.leads, language) : null },
        { key: 'team-total-won', label: t('campaignQuality.won'), value: totals.measured ? formatNumber(totals.won, language) : null, tone: 'good' },
        { key: 'team-win-rate', label: t('users.winRate'), value: totals.measured && totals.leads > 0 ? `${Math.round((totals.won / totals.leads) * 100)}%` : null, tone: 'good' },
      ]} />

      {shown.length === 0 && shownInvites.length === 0 ? (
        <p className="py-8 text-center text-[var(--color-ink-subtle)]">{t('common.noResults')}</p>
      ) : (
        <CompactList label={t('users.title')} testId="team-cards">
          {shown.map((m) => {
            const stuck = !m.active && (m.leads ?? 0) > 0
            const none = m.active && m.leads === 0
            const tone = stuck ? 'bad' : none ? 'warn' : m.active ? 'good' : 'neutral'
            const note = stuck ? t('users.orphanedBody', { count: m.leads ?? 0 }) : none ? t('users.idleBody') : null

            return (
              <CompactRow
                key={m.id}
                testId={`team-card-${m.id}`}
                tone={tone}
                mark={m.active ? t('common.active') : t('common.inactive')}
                className={cn(!m.active && !stuck && 'opacity-70')}
                title={`${m.name}${m.isYou ? ` (${t('nav.profile')})` : ''}`}
                subtitle={[m.email, m.roleLabel, note].filter(Boolean).join(' · ')}
                figure={num(m.leads)}
                action={(
                  <span className="flex items-center gap-1">
                    <span className="hidden text-[0.8125rem] text-[var(--color-ink-muted)] sm:inline" title={`${t('campaignQuality.qualified')} / ${t('campaignQuality.won')}`}>{num(m.qualified)} / {num(m.won)}</span>
                    {stuck && <Link to={`/leads?assigned_to=${m.id}`} data-testid={`team-reassign-${m.id}`} className="pressable inline-flex items-center gap-1 rounded-full bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] px-2.5 py-0.5 text-[0.8125rem] text-[var(--color-danger)]"><ArrowUpLeft className="size-3.5" aria-hidden />{t('users.reassign')}</Link>}
                    {m.actions}
                  </span>
                )}
              >
                <span className="hidden shrink-0 text-[0.8125rem] text-[var(--color-ink-muted)] sm:inline" title={m.lastSeen ?? undefined}>{m.lastSeen ?? '—'}</span>
              </CompactRow>
            )
          })}
          {shownInvites.map((i) => (
            <CompactRow
              key={i.id}
              testId={`invitation-${i.email}`}
              tone={i.expired ? 'warn' : 'neutral'}
              icon={MailPlus}
              mark={t('users.invited')}
              title={i.name ?? '—'}
              subtitle={[i.email, i.roleLabel, i.expired ? i.note : null].filter(Boolean).join(' · ')}
              action={i.actions}
            >
              <Badge tone={i.expired ? 'neutral' : 'info'}>{t('users.invited')}</Badge>
            </CompactRow>
          ))}
        </CompactList>
      )}
    </div>
  )
}
