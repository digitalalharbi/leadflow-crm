import { useMemo, useState, type FormEvent } from 'react'
import { Hint } from '@/components/boards/Hint'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlarmClock, Building2, Check, Flame, Pencil, Plus, Search, Star } from 'lucide-react'
import { brandRamp } from '@/components/visual'
import type { Tone } from '@/components/visual/tones'
import { RankedRingBoard, type RankedRow } from '@/components/boards/RankedRingBoard'
import { useTranslation } from 'react-i18next'
import { apiPatch, apiPost, ApiError } from '@/lib/api'
import { FilterChips, OptionChips } from '@/components/boards/FilterChips'
import { useCompanies } from '@/features/companies'
import { fetchAssignableUsers, fetchProjectsWithMetrics } from '@/features/leads'
import { can, useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { Link } from 'react-router-dom'
import { formatCurrency, formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'
import {
  Badge, BoardCard, BoardGrid, Button, Card, CardBody, Drawer, EmptyState, ErrorState, Input, PageHeader,
  SkeletonTable,
} from '@/components/ui'
import { MiniTrend } from '@/components/charts/MiniTrend'
import type { Project, ProjectMetrics } from '@/types/api'

const EMPTY = { name: '', developer_name: '', location: '', starting_price: '', status: 'active' }

export function ProjectsPage() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const user = useAuth((s) => s.user)
  const branding = useAuth((s) => s.branding)
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [editing, setEditing] = useState<Project | null>(null)
  const [open, setOpen] = useState(false)
  const [form, setForm] = useState(EMPTY)
  const [team, setTeam] = useState<string[]>([])
  const [companyId, setCompanyId] = useState('')
  const { data: companyData } = useCompanies()
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})

  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ['projects'],
    queryFn: fetchProjectsWithMetrics,
  })

  // Only people a lead can actually be given to.
  const { data: assignees = [] } = useQuery({
    queryKey: ['assignable-users'],
    queryFn: fetchAssignableUsers,
  })

  const mutation = useMutation({
    mutationFn: () => {
      const payload = {
        name: form.name,
        developer_name: form.developer_name || null,
        location: form.location || null,
        starting_price: form.starting_price ? Number(form.starting_price) : null,
        status: form.status,
        team,
        // Null puts the project back with the holding.
        company_id: companyId || null,
      }

      return editing ? apiPatch(`/projects/${editing.id}`, payload) : apiPost('/projects', payload)
    },
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['projects'] })
      toast(t('settings.saved'), 'success')
      close()
    },
    onError: (caught) => {
      if (caught instanceof ApiError && caught.status === 422 && caught.errors) {
        const next: Record<string, string> = {}
        for (const [field, messages] of Object.entries(caught.errors)) {
          if (messages[0]) next[field] = messages[0]
        }
        setFieldErrors(next)
      } else {
        toast(translateError(caught), 'error')
      }
    },
  })

  function openCreate() {
    setEditing(null)
    setForm(EMPTY)
    setTeam([])
    setCompanyId('')
    setFieldErrors({})
    setOpen(true)
  }

  function openEdit(project: Project) {
    setEditing(project)
    setForm({
      name: project.name,
      developer_name: project.developer_name ?? '',
      location: project.location ?? '',
      starting_price: project.starting_price?.toString() ?? '',
      status: project.status,
    })
    setTeam((project.team ?? []).map((member) => member.id))
    setCompanyId(project.company?.id ?? '')
    setFieldErrors({})
    setOpen(true)
  }

  function close() {
    setOpen(false)
    setEditing(null)
    setForm(EMPTY)
    setTeam([])
    setCompanyId('')
  }

  function handleSubmit(event: FormEvent) {
    event.preventDefault()
    setFieldErrors({})
    mutation.mutate()
  }

  const canManage = can.manageProjects(user)
  const currency = branding?.currency ?? 'SAR'

  const projects = data?.projects ?? []
  const metricsById = new Map((data?.metrics ?? []).map((row) => [row.id, row]))

  const [search, setSearch] = useState('')
  const [statusFilter, setStatusFilter] = useState('')
  const [sortKey, setSortKey] = useState<'leads' | 'won' | 'name'>('leads')
  const shownProjects = useMemo(() => {
    const q = search.trim().toLowerCase()
    const list = (data?.projects ?? []).filter((p) =>
      (!q || [p.name, p.location, p.developer_name, p.company?.name].some((v) => v?.toLowerCase().includes(q)))
      && (!statusFilter || p.status === statusFilter))
    const rows = new Map((data?.metrics ?? []).map((row) => [row.id, row]))
    const by = (id: string) => (sortKey === 'won' ? rows.get(id)?.won : rows.get(id)?.leads) ?? -1
    return sortKey === 'name' ? list.toSorted((a, b) => a.name.localeCompare(b.name, i18n.language)) : list.toSorted((a, b) => by(b.id) - by(a.id))
  }, [data, search, statusFilter, sortKey, i18n.language])

  return (
    <>
      <PageHeader
        title={t('projects.title')}
        subtitle={t('projects.subtitle')}
        actions={
          canManage ? (
            <Button icon={<Plus className="size-4" />} onClick={openCreate}>
              {t('projects.addProject')}
            </Button>
          ) : undefined
        }
      />

      {/*
        All projects at a glance before the cards: how many leads, how many
        qualified, booked and sold, and which project brings them.
      */}
      {(data?.metrics?.length ?? 0) > 0 && <ProjectsSummary projects={projects} metrics={data!.metrics} />}

      <Card className="overflow-hidden">
        {isError ? (
          <ErrorState message={translateError(error)} onRetry={() => void refetch()} />
        ) : isLoading ? (
          <SkeletonTable rows={5} cols={5} />
        ) : projects.length === 0 ? (
          <EmptyState
            icon={<Building2 className="size-6" />}
            title={t('projects.emptyTitle')}
            body={t('projects.emptyBody')}
            actions={
              canManage ? (
                <Button icon={<Plus className="size-4" />} onClick={openCreate}>
                  {t('projects.addProject')}
                </Button>
              ) : undefined
            }
          />
        ) : (
          /*
            Cards rather than a table. A project is a business unit, and the
            question a developer has is which of theirs is selling — a row of
            one-line facts answers "what is it called", which nobody is asking.
          */
          <div className="space-y-3 p-3">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2" data-testid="projects-toolbar">
              <div className="relative min-w-48 flex-1">
                <Search aria-hidden className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-[var(--color-ink-subtle)]" />
                <input value={search} onChange={(e) => setSearch(e.target.value)} aria-label={t('common.search')} placeholder={t('common.search')} data-testid="projects-search" className="field w-full ps-9" />
              </div>
              <FilterChips label={t('common.status')} testId="projects-status" value={statusFilter} onChange={setStatusFilter} allLabel={t('common.all')}
                options={[{ key: 'active', label: t('projects.statusActive') }, { key: 'paused', label: t('projects.statusPaused') }, { key: 'sold_out', label: t('projects.statusSoldOut') }]} />
              <div className="flex items-center gap-1.5">
                <span className="t-caption shrink-0">{t('users.sortBy')}</span>
                <OptionChips label={t('users.sortBy')} testId="projects-sort" value={sortKey} onChange={(k) => setSortKey(k as 'leads' | 'won' | 'name')}
                  options={[{ key: 'leads', label: t('projects.leadsCount') }, { key: 'won', label: t('campaignQuality.won') }, { key: 'name', label: t('projects.name') }]} />
              </div>
            </div>
            {shownProjects.length === 0 && <p className="py-6 text-center text-[var(--color-ink-subtle)]">{t('common.noResults')}</p>}
            <BoardGrid min="20rem" className="gap-3" testId="projects-grid">
            {shownProjects.map((project) => (
              <ProjectCard
                key={project.id}
                project={project}
                metrics={metricsById.get(project.id)}
                currency={currency}
                canManage={canManage}
                onEdit={() => openEdit(project)}
              />
            ))}
            </BoardGrid>
          </div>
        )}
      </Card>

      {/*
        A drawer: this is a project's details, and it opens over the grid of
        projects somebody is comparing it against.
      */}
      <Drawer
        open={open}
        onClose={close}
        testId="project-drawer"
        title={editing ? t('common.edit') : t('projects.addProject')}
        footer={
          <>
            <Button variant="ghost" onClick={close}>{t('common.cancel')}</Button>
            <Button type="submit" form="project-form" loading={mutation.isPending}>{t('common.save')}</Button>
          </>
        }
      >
        <form id="project-form" onSubmit={handleSubmit} className="space-y-4" noValidate>
          <Input
            required
            label={t('projects.name')}
            value={form.name}
            error={fieldErrors.name}
            onChange={(e) => setForm((prev) => ({ ...prev, name: e.target.value }))}
          />
          {(companyData?.companies.length ?? 0) > 0 && (
            <FilterChips
              label={t('company.title')}
              allLabel={t('company.holdingOwn')}
              testId="project-company"
              value={companyId}
              onChange={setCompanyId}
              options={(companyData?.companies ?? []).map((c) => ({ key: String(c.id), label: c.name }))}
            />
          )}

          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              label={t('projects.developer')}
              hint={t('common.optional')}
              value={form.developer_name}
              onChange={(e) => setForm((prev) => ({ ...prev, developer_name: e.target.value }))}
            />
            <Input
              label={t('projects.location')}
              hint={t('common.optional')}
              value={form.location}
              onChange={(e) => setForm((prev) => ({ ...prev, location: e.target.value }))}
            />
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              dir="ltr"
              inputMode="numeric"
              label={t('projects.startingPrice')}
              hint={t('common.optional')}
              value={form.starting_price}
              error={fieldErrors.starting_price}
              onChange={(e) => setForm((prev) => ({ ...prev, starting_price: e.target.value }))}
            />
            <OptionChips
              label={t('common.status')}
              testId="project-status"
              value={form.status}
              onChange={(v) => setForm((prev) => ({ ...prev, status: v }))}
              options={[
                { key: 'active', label: t('projects.statusActive') },
                { key: 'paused', label: t('projects.statusPaused') },
                { key: 'sold_out', label: t('projects.statusSoldOut') },
              ]}
            />
          </div>

          {/*
            Who works this project.

            A developer selling three compounds does not have one sales team, it
            has three: the rep who knows النرجس can answer what the service
            charge covers, and the rep who does not has to go and ask. Leaving
            it empty means anybody, which is what every workspace starts as —
            nothing about assignment changes until somebody fills this in.
          */}
          <fieldset className="space-y-2">
            <legend className="t-small mb-1 font-medium">{t('projects.team')}</legend>
            <Hint text={t('projects.teamHint')} />

            {assignees.length === 0 ? (
              <p className="t-caption">{t('projects.teamNobody')}</p>
            ) : (
              <div className="flex flex-wrap gap-2" data-testid="project-team">
                {assignees.map((person) => {
                  const chosen = team.includes(person.id)

                  return (
                    <button
                      key={person.id}
                      type="button"
                      aria-pressed={chosen}
                      data-testid={`project-team-${person.id}`}
                      onClick={() =>
                        setTeam((previous) =>
                          chosen
                            ? previous.filter((id) => id !== person.id)
                            : [...previous, person.id],
                        )
                      }
                      className={cn(
                        'pressable rounded-full border px-3 py-1 text-[0.9375rem]',
                        chosen
                          ? 'border-[var(--brand)] bg-[var(--brand)] text-[var(--brand-ink)]'
                          : 'border-[var(--color-border)] text-[var(--color-ink-muted)]',
                      )}
                    >
                      {person.name}
                    </button>
                  )
                })}
              </div>
            )}
          </fieldset>
        </form>
      </Drawer>
    </>
  )
}

/**
 * One project as a board card: the head carries the name and the lead count, the left box says what is happening
 * (the conversion, drawn), the arrow leads to the right box, which says what the project needs, and the foot holds
 * the ways in. Every number opens the leads it counts.
 */
function ProjectCard({
  project, metrics, currency, canManage, onEdit,
}: {
  project: Project
  metrics?: ProjectMetrics
  currency: string
  canManage: boolean
  onEdit: () => void
}) {
  const { t, i18n } = useTranslation()

  // A project with no metrics row has not been measured: it reads as a dash, never as zero.
  const measured = metrics !== undefined
  const leads = metrics?.leads ?? 0
  const priority = metrics?.priority ?? 0
  const awaiting = metrics?.awaiting_contact ?? 0
  const hot = metrics?.hot ?? 0
  const color = project.company?.color ?? 'var(--brand)'
  const tone: Tone = project.status !== 'active' ? 'neutral' : priority > 0 || awaiting > 0 ? 'bad' : hot > 0 ? 'warn' : 'good'
  const rate = measured && leads > 0 ? Math.round(((metrics?.qualified ?? 0) / leads) * 100) : null
  const statusLabel = t(project.status === 'active' ? 'projects.statusActive' : project.status === 'paused' ? 'projects.statusPaused' : 'projects.statusSoldOut')
  const base = `/leads?project_id=${project.id}`

  const stat = (label: string, value: number | null, to: string, testId?: string) => (
    <Link to={to} data-testid={testId} className="flex min-h-7 items-center justify-between gap-2 rounded-md px-1 hover:bg-[var(--color-surface-sunken)]">
      <span className="truncate text-[0.8125rem]">{label}</span>
      <span className="tabular text-[1rem] font-bold">{value === null ? '—' : formatNumber(value, i18n.language)}</span>
    </Link>
  )

  return (
    <BoardCard
      testId="project-card"
      tone={tone}
      icon={Building2}
      title={project.name}
      figure={
        <Link to={base} data-testid="project-leads" className="hover:underline">
          {measured ? formatNumber(leads, i18n.language) : '—'}
        </Link>
      }
      share={rate}
      what={
        <span className="flex w-full min-w-0 flex-col gap-1">
          {stat(t('campaignQuality.qualified'), measured ? (metrics?.qualified ?? 0) : null, `${base}&qualification_status=qualified`, 'project-qualified')}
          {stat(t('campaignQuality.appointments'), measured ? (metrics?.appointments ?? 0) : null, `${base}&status[]=appointment`)}
          {stat(t('campaignQuality.won'), measured ? (metrics?.won ?? 0) : null, `${base}&status[]=won`)}
          {metrics?.trend && (
            <MiniTrend values={metrics.trend} color={color} label={t('projects.trend', { count: metrics.trend.reduce((sum, n) => sum + n, 0) })} />
          )}
        </span>
      }
      decision={
        <span className="flex min-w-0 flex-col items-start gap-1" data-testid="project-attention">
          {priority > 0 && (
            <AttentionChip tone="danger" icon={<Star className="size-3 fill-current" />} to={`${base}&priority=1`}>
              {t('projects.attention.priority', { count: priority })}
            </AttentionChip>
          )}
          {awaiting > 0 && (
            <AttentionChip tone="danger" icon={<AlarmClock className="size-3" />} to={`${base}&awaiting_contact=1`}>
              {t('projects.attention.awaiting', { count: awaiting })}
            </AttentionChip>
          )}
          {hot > 0 && (
            <AttentionChip tone="warning" icon={<Flame className="size-3" />} to={`${base}&temperature[]=hot`}>
              {t('projects.attention.hot', { count: hot })}
            </AttentionChip>
          )}
          {!(priority || awaiting || hot) && <span className="inline-flex items-center gap-1"><Check className="size-3.5" aria-hidden />{t('projects.attention.none')}</span>}
        </span>
      }
      foot={
        <>
          <Link to={`/projects/${project.id}`} className="inline-flex items-center gap-1 text-[var(--brand)] hover:underline" data-testid="project-open">
            {t('projects.open')}
          </Link>
          <Badge tone={project.status === 'active' ? 'success' : project.status === 'paused' ? 'warning' : 'neutral'}>{statusLabel}</Badge>
          {canManage && (
            <Button variant="ghost" size="icon" aria-label={t('common.edit')} onClick={onEdit}>
              <Pencil className="size-4" />
            </Button>
          )}
          <Link to={`/projects/${project.id}`} className="hover:text-[var(--brand)]" data-testid="project-files-count">
            {t('projects.filesCount', { count: metrics?.files ?? 0 })}
          </Link>
        </>
      }
      meta={
        <span className="flex min-w-0 items-center gap-1.5" title={[project.company?.name, project.location, project.developer_name].filter(Boolean).join(' · ')}>
          {project.company && (
            <span className="inline-flex items-center gap-1 font-medium text-[var(--color-ink)]" data-testid="project-company-chip">
              <span aria-hidden className="size-1.5 rounded-full" style={{ background: color }} />
              {project.company.name}
            </span>
          )}
          {project.starting_price != null && (
            <span className="tabular" dir="ltr">{formatCurrency(project.starting_price, currency, i18n.language)}</span>
          )}
        </span>
      }
    />
  )
}

function AttentionChip({
  tone, icon, to, children,
}: {
  tone: 'danger' | 'warning'
  icon: React.ReactNode
  to: string
  children: React.ReactNode
}) {
  return (
    <Link
      to={to}
      className={cn(
        'pressable inline-flex min-h-7 max-w-full items-center gap-1 rounded-full px-2 py-0.5 text-[0.8125rem] font-medium',
        tone === 'danger'
          ? 'bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] text-[var(--color-danger)]'
          : 'bg-[color-mix(in_srgb,var(--color-warning)_14%,transparent)] text-[var(--color-warning)]',
      )}
    >
      {icon}
      <span className="truncate">{children}</span>
    </Link>
  )
}

/**
 * The portfolio in ONE board: a ring and a ranked list of projects, the metric chips switch what both measure,
 * clicking a project opens it. A project with no measurement stays in the list as a dash, never as zero.
 */
function ProjectsSummary({ projects, metrics }: { projects: Project[]; metrics: ProjectMetrics[] }) {
  const { t, i18n } = useTranslation()
  const fmt = (v: number) => formatNumber(v, i18n.language)
  const names = new Map(projects.map((p) => [p.id, p]))
  const ramp = brandRamp(Math.max(3, metrics.length))
  const rows: RankedRow[] = metrics.map((row, index) => ({
    key: row.id,
    label: names.get(row.id)?.name ?? '—',
    color: names.get(row.id)?.company?.color ?? ramp[index % ramp.length],
    href: `/projects/${row.id}`,
    values: {
      leads: row.leads,
      qualified: row.qualified,
      appointments: row.appointments,
      won: row.won,
      rate: row.leads > 0 ? Math.round((row.qualified / row.leads) * 100) : null,
    },
  }))

  return (
    <Card className="mb-3 min-w-0" data-testid="projects-summary">
      <CardBody>
        <RankedRingBoard
          rows={rows}
          initialMetric="leads"
          testId="projects-board"
          metrics={[
            { key: 'leads', label: t('projects.summary.leads'), format: fmt },
            { key: 'qualified', label: t('projects.summary.qualified'), format: fmt },
            { key: 'appointments', label: t('projects.summary.appointments'), format: fmt },
            { key: 'won', label: t('projects.summary.won'), format: fmt },
            { key: 'rate', label: t('projects.summary.rate'), format: (v) => `${v}%`, additive: false },
          ]}
        />
      </CardBody>
    </Card>
  )
}
