import { useMemo, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { MailPlus, Search, UserX, Hourglass, ArrowUpLeft } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilterChips, OptionChips } from '@/components/boards/FilterChips'
import { Badge, BoardCard, BoardGrid, MetricPill } from '@/components/ui'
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

  const peak = Math.max(1, ...members.map((m) => m.leads ?? 0))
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

      <div className="flex flex-wrap gap-1.5" data-testid="team-summary">
        <MetricPill testId="team-total-people" label={t('users.title')} value={members.length} tone="brand" />
        <MetricPill testId="team-total-leads" label={t('users.leadsAssigned')} value={totals.measured ? formatNumber(totals.leads, language) : null} />
        <MetricPill testId="team-total-won" label={t('campaignQuality.won')} value={totals.measured ? formatNumber(totals.won, language) : null} tone="good" />
        <MetricPill testId="team-win-rate" label={t('users.winRate')} value={totals.measured && totals.leads > 0 ? `${Math.round((totals.won / totals.leads) * 100)}%` : null} tone="good" />
      </div>

      {shown.length === 0 && shownInvites.length === 0 ? (
        <p className="py-8 text-center text-[var(--color-ink-subtle)]">{t('common.noResults')}</p>
      ) : (
        <BoardGrid as="ul" fill min="17rem" testId="team-cards">
          {shown.map((m) => {
            const pct = (n: number | null) => (n === null || peak === 0 ? 0 : Math.min(100, (n / peak) * 100))
            const stuck = !m.active && (m.leads ?? 0) > 0
            const none = m.active && m.leads === 0

            return (
              <BoardCard
                key={m.id}
                as="li"
                testId={`team-card-${m.id}`}
                tone={stuck ? 'bad' : none ? 'warn' : m.active ? 'good' : 'neutral'}
                attrs={{ 'data-state': stuck ? 'orphaned' : none ? 'idle' : m.active ? 'active' : 'inactive' }}
                className={cn(!m.active && !stuck && 'opacity-70')}
                mark={<span aria-hidden className="grid size-10 shrink-0 place-items-center rounded-full text-[0.875rem] font-bold text-white" style={{ background: markColor(m.name) }}>{initials(m.name)}</span>}
                title={`${m.name}${m.isYou ? ` (${t('nav.profile')})` : ''}`}
                subtitle={m.email}
                badge={<Badge tone={m.active ? 'success' : 'neutral'}>{m.active ? t('common.active') : t('common.inactive')}</Badge>}
                what={stuck ? t('users.orphanedBody', { count: m.leads ?? 0 }) : none ? t('users.idleBody') : undefined}
                decision={stuck ? t('users.orphanedDo') : none ? t('users.idleDo') : undefined}
                decisionTestId={stuck || none ? `team-decision-${m.id}` : undefined}
                foot={(
                  <>
                    {stuck && <Link to={`/leads?assigned_to=${m.id}`} data-testid={`team-reassign-${m.id}`} className="pressable inline-flex items-center gap-1 rounded-full bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] px-2.5 py-0.5 text-[var(--color-danger)]"><ArrowUpLeft className="size-3.5" aria-hidden />{t('users.reassign')}</Link>}
                    {m.actions}
                  </>
                )}
                meta={m.lastSeen ?? '—'}
              >
                <div className="flex flex-wrap items-center gap-1.5">
                  <span className="max-w-full truncate rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]" title={m.roleLabel}>{m.roleLabel}</span>
                  {stuck && <UserX className="size-4 text-[var(--color-danger)]" aria-label={t('users.orphaned')} />}
                </div>
                <div className="space-y-1.5" aria-label={`${t('users.leadsAssigned')} ${num(m.leads)}`}>
                  {([['leads', m.leads, 'var(--brand)'], ['qualified', m.qualified, 'var(--color-status-qualified, var(--brand))'], ['won', m.won, 'var(--color-status-won)']] as const).map(([k, v, color]) => (
                    <div key={k} className="flex items-center gap-2" title={k === 'leads' ? t('users.leadsAssigned') : k === 'qualified' ? t('campaignQuality.qualified') : t('campaignQuality.won')}>
                      <span className="t-caption w-16 shrink-0 truncate">{k === 'leads' ? t('users.leadsAssigned') : k === 'qualified' ? t('campaignQuality.qualified') : t('campaignQuality.won')}</span>
                      <span className="h-1.5 min-w-0 flex-1 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]">
                        <span data-chart-mark className="block h-full rounded-full" style={{ width: `${pct(v)}%`, background: color }} />
                      </span>
                      <span className="tabular w-9 shrink-0 text-end text-[0.875rem] font-medium">{num(v)}</span>
                    </div>
                  ))}
                </div>
              </BoardCard>
            )
          })}
          {shownInvites.map((i) => (
            <BoardCard
              key={i.id}
              as="li"
              testId={`invitation-${i.email}`}
              tone={i.expired ? 'warn' : 'brand'}
              icon={MailPlus}
              className="border-dashed"
              title={i.name ?? '—'}
              subtitle={i.email}
              badge={<Badge tone={i.expired ? 'neutral' : 'info'}>{t('users.invited')}</Badge>}
              what={i.expired ? i.note : undefined}
              decision={i.expired ? t('users.expiredDo') : undefined}
              foot={i.actions}
              meta={i.expired ? <Hourglass className="inline size-3.5" aria-hidden /> : i.note}
            >
              <span className="inline-flex max-w-full truncate rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]" title={i.roleLabel}>{i.roleLabel}</span>
            </BoardCard>
          ))}
        </BoardGrid>
      )}
    </div>
  )
}
