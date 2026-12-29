import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react'
import { Link, useNavigate, useNavigationType, useSearchParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { LinkFilterChips } from '@/components/leads/LinkFilterChips'
import { SourcePath } from '@/components/sources/SourcePath'
import { LastUpdated } from '@/components/ui/LastUpdated'
import { Download, Plug, Plus, Users2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { ExportsModal } from '@/components/exports/ExportsModal'
import { BULK_FILTER_MAX, FUNNEL_STEPS, fetchAssignableUsers, fetchLeads, projectListQuery, type LeadFilters } from '@/features/leads'
import { can, useAuth, useEntitled } from '@/stores/auth'
import { useDebounced } from '@/hooks/useDebounced'
import { useApiError } from '@/hooks/useApiError'
import { LeadsBoard } from '@/components/leads/LeadsBoard'
import { LeadsTable } from '@/components/leads/LeadsTable'
import { clearListPosition, readListPosition, saveListPosition } from '@/lib/listPosition'
import { LeadFiltersBar } from '@/components/leads/LeadFilters'

import { LeadFormDrawer } from '@/components/leads/LeadFormDrawer'
import { BulkBar } from '@/components/leads/BulkBar'
import {
  Button, Card, EmptyState, ErrorState, PageHeader, Pagination,
  SkeletonTable,
} from '@/components/ui'

export function LeadsPage() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const translateError = useApiError()
  const [searchParams, setSearchParams] = useSearchParams()

  // `?new=1` is how the command palette's "create a lead" lands here: the form is already open.
  // Any value opens it. The phone's centre action sends a new value on every tap, so the form opens each time, even when
  // this page is already open and the last tap's value has not left the address yet.
  const newKey = searchParams.get('new')
  const wantsNew = newKey !== null
  const [createOpen, setCreateOpen] = useState(() => wantsNew)

  useEffect(() => {
    if (newKey !== null) setCreateOpen(true)
  }, [newKey])

  const closeCreate = () => {
    setCreateOpen(false)

    if (wantsNew) {
      setSearchParams((params) => {
        const next = new URLSearchParams(params)
        next.delete('new')

        return next
      }, { replace: true })
    }
  }
  const [exportOpen, setExportOpen] = useState(false)
  // The leads ticked for a bulk action. They belong to the list on screen: a new filter or page starts a new choice.
  const [selected, setSelected] = useState<string[]>([])
  // "Every lead that matches the filters", beyond the page on screen — the server resolves the same filters itself.
  const [allMatching, setAllMatching] = useState(false)
  const tableRef = useRef<HTMLDivElement>(null)

  // Deep links from the dashboard pre-seed the filters, so every tile on the
  // "today" row lands on exactly the list it names.
  const navigate = useNavigate()
  const navigationType = useNavigationType()
  // Back from a lead: the list comes back as it was left. Only a history pop does this and only with a bare address.
  const restored = useRef(navigationType === 'POP' && searchParams.toString() === '' ? readListPosition() : null)
  const [search, setSearch] = useState(() => restored.current?.search ?? '')
  const debouncedSearch = useDebounced(search)
  const [filters, setFilters] = useState<LeadFilters>(() => {
    if (restored.current) return restored.current.filters
    const multi = (key: string) => {
      // Both spellings: `?status[]=new` from the filters and `?temperature=hot`
      // from the links the command center and dashboard have always written.
      const values = [...searchParams.getAll(`${key}[]`), ...searchParams.getAll(key)]
      return values.length > 0 ? values : undefined
    }

    return {
      page: 1,
      per_page: 25,
      status: multi('status'),
      temperature: multi('temperature'),
      classification: multi('classification'),
      platform: multi('platform'),
      project_id: searchParams.get('project_id') ?? undefined,
      assigned_to: searchParams.get('assigned_to') ?? undefined,
      follow_up: searchParams.get('follow_up') ?? undefined,
      tag: searchParams.get('tag') ?? undefined,
      date_from: searchParams.get('date_from') ?? undefined,
      date_to: searchParams.get('date_to') ?? undefined,
      overdue: searchParams.get('overdue') === '1' || undefined,
      priority: searchParams.get('priority') === '1' || undefined,
      // The dashboard's "first contact overdue" and "replied" links: the URL carries the filter and the list applies it.
      awaiting_contact: searchParams.get('awaiting_contact') === '1' || undefined,
      // The home gauge's «not contacted» number and the coverage board: the list applies the same LeadCounters rule.
      contact: ['attempted', 'unattempted', 'reached', 'attempted_in_target'].includes(searchParams.get('contact') ?? '') ? (searchParams.get('contact') as string) : undefined,
      // The team board's «late» number: a missed first-contact deadline or an overdue follow-up, defined once on the server.
      late: searchParams.get('late') === '1' || undefined,
      replied: searchParams.get('replied') === '1' || undefined,
      open: searchParams.get('open') === '1' || undefined,
      wrong_fit: searchParams.get('wrong_fit') === '1' || undefined,
      /*
       * The drill-down from the data quality screen. Without this the URL
       * carries the filter, the list ignores it, and the page shows every lead
       * under a heading that promised ten — the count and its list disagreeing
       * in the one place a manager went looking for the difference.
       */
      data_issue: searchParams.get('data_issue') ?? undefined,
      // The command center's "stalled" row and the saved lists link here.
      view: searchParams.get('view') ?? undefined,
      rule_match: /^[0-9a-f-]{36}$/i.test(searchParams.get('rule_match') ?? '') ? (searchParams.get('rule_match') as string) : undefined,
      unassigned: searchParams.get('unassigned') === 'true' || undefined,
      // The list behind a form-aftercare number: the form, and the step and state it counted.
      landing_form: searchParams.get('landing_form') ?? undefined,
      aftercare: searchParams.get('aftercare') ?? undefined,
      // The list behind a tracking number: the link (or channel, or "no link") and the funnel step it counted.
      tracking_link: multi('tracking_link'),
      source_channel: searchParams.get('source_channel') ?? undefined,
      source_kind: ['received', 'duplicates', 'all'].includes(searchParams.get('source_kind') ?? '') ? (searchParams.get('source_kind') as 'received' | 'duplicates' | 'all') : undefined,
      source_days: Number(searchParams.get('source_days')) > 0 ? Number(searchParams.get('source_days')) : undefined,
      // The list behind a campaign's or an ad's number: the marketing screens count by the lead's link to the synced row.
      campaign_id: searchParams.get('campaign_id') ?? undefined,
      adset_id: searchParams.get('adset_id') ?? undefined,
      ad_id: searchParams.get('ad_id') ?? undefined,
      stalled: searchParams.get('stalled') === '1' || undefined,
      qualification_status: multi('qualification_status'),
      lost_reason: multi('lost_reason'),
      campaign_name: searchParams.get('campaign_name') ?? undefined,
      // `?hier[source]=meta&hier[campaign]=C1`: only the steps the server knows, each one value.
      hier: (() => {
        const out: Record<string, string> = {}
        for (const [k, v] of searchParams.entries()) {
          const m = /^hier\[(source|account|campaign|ad_set|ad|content|form)\]$/.exec(k)
          if (m && v !== '') out[m[1]] = v
        }
        return Object.keys(out).length > 0 ? out : undefined
      })(),
      campaign_ref: multi('campaign_ref'),
      ad_ref: multi('ad_ref'),
      touched: ['0', '1'].includes(searchParams.get('touched') ?? '') ? (searchParams.get('touched') as '0' | '1') : undefined,
      touch_channel: searchParams.get('touch_channel') ?? undefined,
      funnel: (FUNNEL_STEPS as readonly string[]).includes(searchParams.get('funnel') ?? '') ? (searchParams.get('funnel') as string) : undefined,
    }
  })

  const query = useMemo(
    () => ({ ...filters, search: debouncedSearch || undefined }),
    [filters, debouncedSearch],
  )

  const { data, isLoading, isError, error, refetch, isFetching, dataUpdatedAt } = useQuery({
    queryKey: ['leads', query],
    queryFn: () => fetchLeads(query),
    placeholderData: (previous) => previous,
  })

  const { data: projects = [] } = useQuery({ ...projectListQuery })
  const { data: users = [] } = useQuery({
    queryKey: ['assignable-users'],
    queryFn: fetchAssignableUsers,
    enabled: can.seeAllLeads(user),
  })

  const leads = data?.data ?? []
  const isFiltered =
    Boolean(debouncedSearch) ||
    Boolean(filters.status?.length) ||
    Boolean(filters.temperature?.length) ||
    Boolean(filters.classification?.length) ||
    Boolean(filters.platform?.length) ||
    Boolean(filters.project_id) ||
    Boolean(filters.assigned_to) ||
    Boolean(filters.follow_up) ||
    Boolean(filters.tag) ||
    Boolean(filters.overdue) ||
    Boolean(filters.priority) ||
    Boolean(filters.awaiting_contact) ||
    Boolean(filters.contact) ||
    Boolean(filters.late) ||
    Boolean(filters.replied) ||
    Boolean(filters.open) ||
    Boolean(filters.wrong_fit) ||
    Boolean(filters.data_issue) ||
    Boolean(filters.view) ||
    Boolean(filters.rule_match) ||
    Boolean(filters.landing_form || filters.aftercare) ||
    Boolean(filters.unassigned) ||
    Boolean(filters.tracking_link?.length) ||
    Boolean(filters.source_channel) ||
    Boolean(filters.campaign_id || filters.adset_id || filters.ad_id) ||
    Boolean(filters.stalled) ||
    Boolean(filters.qualification_status?.length) ||
    Boolean(filters.lost_reason?.length) ||
    Boolean(filters.campaign_name) ||
    Boolean(filters.hier) ||
    Boolean(filters.campaign_ref?.length) ||
    Boolean(filters.ad_ref?.length) ||
    Boolean(filters.touched) ||
    Boolean(filters.touch_channel) ||
    Boolean(filters.funnel) ||
    Boolean(filters.cf)

  const exportsOn = useEntitled('exports')

  useEffect(() => {
    setSelected([])
    setAllMatching(false)
  }, [query])

  const pageIds = leads.map((lead) => lead.id)
  const allOnPage = pageIds.length > 0 && pageIds.every((id) => selected.includes(id))
  const toggle = (id: string) => {
    setAllMatching(false)
    setSelected((current) => (current.includes(id) ? current.filter((x) => x !== id) : [...current, id]))
  }
  const clearSelection = () => {
    setSelected([])
    setAllMatching(false)
  }
  const shown = leads.length
  const total = data?.meta?.total ?? shown
  // The page and its size describe the screen, not the set: the server takes the rest and resolves it again itself.
  const matchingFilters = { ...query, page: undefined, per_page: undefined }

  const scroller = () => tableRef.current?.querySelector<HTMLElement>('.overflow-y-auto') ?? null

  // Put the scroll back once the saved page of rows is on screen, then forget it so a later refetch never moves the list.
  useLayoutEffect(() => {
    const saved = restored.current
    if (!saved || shown === 0) return
    const box = scroller()
    if (box) box.scrollTop = saved.scroll
    window.scrollTo(0, saved.pageScroll)
    restored.current = null
    clearListPosition()
  }, [shown])

  function openLead(id: string) {
    saveListPosition({ filters, search, scroll: scroller()?.scrollTop ?? 0, pageScroll: window.scrollY })
    navigate(`/leads/${id}`)
  }

  function resetFilters() {
    setSearch('')
    setFilters({ page: 1, per_page: 25 })
  }

  return (
    <>
      <LastUpdated at={dataUpdatedAt} />
      <PageHeader
        title={t('leads.title')}
        subtitle={t('leads.subtitle')}
        actions={
          <>
            {can.seeAllLeads(user) && exportsOn && (
              <Button
                variant="outline"
                icon={<Download className="size-4" />}
                onClick={() => setExportOpen(true)}
                data-testid="leads-export"
              >
                {t('common.export')}
              </Button>
            )}
            <Button icon={<Plus className="size-4" />} onClick={() => setCreateOpen(true)}>
              {t('leads.addLead')}
            </Button>
          </>
        }
      />

      {/* One board: the lanes, the lists, the quality and the sources, each a filter on the rows below. */}
      <LeadsBoard
        query={query as Record<string, unknown>}
        filters={filters}
        onChange={(next) => setFilters((current) => ({ ...current, ...next }))}
        showUnassigned={can.seeAllLeads(user)}
      />

      <LinkFilterChips filters={filters} onChange={(next) => setFilters((current) => ({ ...current, ...next }))} />
      {filters.hier && (
        <div className="mb-2">
          <SourcePath branch={filters.hier} range={{ date_from: filters.date_from, date_to: filters.date_to }} />
        </div>
      )}

      <Card className="overflow-hidden">
        <LeadFiltersBar
          filters={filters}
          onChange={(next) => setFilters((current) => ({ ...current, ...next }))}
          onReset={resetFilters}
          projects={projects}
          users={users}
          showAssignee={can.seeAllLeads(user)}
          search={search}
          onSearchChange={(value) => {
            setSearch(value)
            setFilters((current) => ({ ...current, page: 1 }))
          }}
        />

        {isError ? (
          <ErrorState message={translateError(error)} onRetry={() => void refetch()} />
        ) : isLoading ? (
          <SkeletonTable rows={8} cols={7} />
        ) : shown === 0 ? (
          <EmptyState
            icon={<Users2 className="size-6" />}
            title={isFiltered ? t('leads.emptyFiltered') : t('leads.emptyTitle')}
            body={isFiltered ? undefined : t('leads.emptyBody')}
            actions={
              isFiltered ? (
                <Button variant="outline" onClick={resetFilters}>{t('common.clearFilters')}</Button>
              ) : (
                <>
                  <Button icon={<Plus className="size-4" />} onClick={() => setCreateOpen(true)}>
                    {t('leads.addLead')}
                  </Button>
                  {can.manageIntegrations(user) && (
                    <Link to="/integrations">
                      <Button variant="outline" icon={<Plug className="size-4" />}>
                        {t('leads.connectSource')}
                      </Button>
                    </Link>
                  )}
                </>
              )
            }
          />
        ) : (
          <>
            <label className="flex items-center gap-2 border-b border-[var(--color-line)] px-3 py-2 text-[0.875rem] text-[var(--color-ink-muted)]">
              <input type="checkbox" checked={allOnPage} onChange={() => { setAllMatching(false); setSelected(allOnPage ? [] : pageIds) }} data-testid="leads-select-page" aria-label={t('leads.bulk.selectPage')} className="size-4 accent-[var(--brand)]" />
              {t('leads.bulk.selectPage')}
              <span className="ms-auto tabular-nums" data-testid="leads-count">{total}</span>
            </label>
            <div ref={tableRef} className="p-2">
              <LeadsTable leads={leads} selected={selected} onToggle={toggle} onOpen={openLead} dimmed={isFetching} />
            </div>
            <Pagination meta={data?.meta} onPageChange={(page) => setFilters((current) => ({ ...current, page }))} />
          </>
        )}
      </Card>

      {selected.length > 0 && (
        <BulkBar
          ids={selected}
          people={users.map((u) => ({ id: u.id, name: u.name }))}
          canAssign={can.assignLeads(user)}
          canDelete={user?.role === 'admin'}
          canExport={can.seeAllLeads(user) && exportsOn}
          scope={allMatching ? { filters: matchingFilters as Record<string, unknown>, total } : undefined}
          selectAll={allOnPage && total > pageIds.length ? { total, max: BULK_FILTER_MAX, onSelect: () => setAllMatching(true) } : undefined}
          onClear={clearSelection}
        />
      )}

      <LeadFormDrawer open={createOpen} onClose={closeCreate} />
      <ExportsModal open={exportOpen} onClose={() => setExportOpen(false)} filters={query as Record<string, unknown>} />
    </>
  )
}
