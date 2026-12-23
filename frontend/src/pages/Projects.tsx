import { useMemo, useState, type FormEvent } from 'react'
import { Hint } from '@/components/boards/Hint'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlarmClock, Building2, CalendarCheck, Flame, Pencil, Plus, Search, Star, Target, Trophy, Users } from 'lucide-react'
import { Donut, KpiCard, brandRamp, type DonutSegment } from '@/components/visual'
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
  Badge, Button, Card, CardBody, Drawer, EmptyState, ErrorState, Input, PageHeader,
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
            <div className="grid grid-cols-[repeat(auto-fill,minmax(min(100%,22rem),1fr))] gap-3">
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
            </div>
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
 * One project, as the numbers that say whether it is working.
 *
 * Every metric is a link into the leads it counts, so the card is a way in
 * rather than a summary to read and leave.
 */
function ProjectCard({
  project,
  metrics,
  currency,
  canManage,
  onEdit,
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
  const qualified = metrics?.qualified ?? 0
  const appointments = metrics?.appointments ?? 0
  const won = metrics?.won ?? 0
  const rate = metrics?.qualification_rate ?? 0

  const tone =
    project.status === 'active' ? 'success' : project.status === 'paused' ? 'warning' : 'neutral'

  const statusLabel = t(
    project.status === 'active'
      ? 'projects.statusActive'
      : project.status === 'paused'
        ? 'projects.statusPaused'
        : 'projects.statusSoldOut',
  )

  return (
    <article
      className="relative flex flex-col overflow-hidden rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] shadow-[var(--shadow-card)]"
      data-testid="project-card"
    >
      {/* The company's colour, or the workspace's: a card's owner at a glance,
          and a quiet reason for a row of cards to look like a family. */}
      <span
        aria-hidden
        className="absolute inset-x-0 top-0 h-1"
        style={{ background: project.company?.color ?? 'var(--brand)' }}
      />
      <header className="flex items-start justify-between gap-3 border-b border-[var(--color-line)] px-4 py-3">
        <div className="min-w-0">
          {/* The name is the way in: everything about a project that is not on
              this card — its development activity, its own tabs — lives behind
              it, and a card with no link is a dead end people stop clicking. */}
          <Link to={`/projects/${project.id}`} className="t-card-title truncate hover:underline">
            {project.name}
          </Link>
          <p className="t-caption mt-0.5 truncate">
            {project.company && (
              <span className="me-1.5 inline-flex items-center gap-1 font-medium text-[var(--color-ink)]" data-testid="project-company-chip">
                <span aria-hidden className="size-1.5 rounded-full" style={{ background: project.company.color ?? 'var(--brand)' }} />
                {project.company.name}
                {' · '}
              </span>
            )}
            {[project.location, project.developer_name].filter(Boolean).join(' · ') || '—'}
          </p>
        </div>

        <div className="flex shrink-0 items-center gap-1">
          <Badge tone={tone}>{statusLabel}</Badge>
          {canManage && (
            <Button variant="ghost" size="icon" aria-label={t('common.edit')} onClick={onEdit}>
              <Pencil className="size-4" />
            </Button>
          )}
        </div>
      </header>

      <div className="flex items-baseline justify-between gap-3 px-4 pt-3">
        <Link
          to={`/leads?project_id=${project.id}`}
          className="group min-w-0"
          data-testid="project-leads"
        >
          <span className="t-metric block group-hover:text-[var(--brand)]">
            {measured ? formatNumber(leads, i18n.language) : '—'}
          </span>
          <span className="t-caption">{t('projects.leadsCount')}</span>
        </Link>

        {/* Whether it is moving: the last fortnight, drawn small. */}
        {metrics?.trend && (
          <MiniTrend
            values={metrics.trend}
            color={project.company?.color ?? 'var(--brand)'}
            label={t('projects.trend', { count: metrics.trend.reduce((sum, n) => sum + n, 0) })}
          />
        )}

        {project.starting_price != null && (
          <span className="text-end">
            <span className="tabular block text-[1.0625rem] font-semibold" dir="ltr">
              {formatCurrency(project.starting_price, currency, i18n.language)}
            </span>
            <span className="t-caption">{t('projects.startingPrice')}</span>
          </span>
        )}
      </div>

      {/* The conversion in one bar: how much of this project's interest is
          real, and how much of that closed. */}
      <div className="px-4 pt-3">
        <div className="flex h-2 w-full overflow-hidden rounded-full bg-[var(--color-surface-sunken)]">
          <span
            className="h-full transition-[width] duration-[var(--duration-slow)]"
            style={{
              width: `${leads > 0 ? (qualified / leads) * 100 : 0}%`,
              background: 'var(--chart-1)',
            }}
          />
          <span
            className="h-full transition-[width] duration-[var(--duration-slow)]"
            style={{
              width: `${leads > 0 ? (won / leads) * 100 : 0}%`,
              background: 'var(--color-success)',
            }}
          />
        </div>
      </div>

      <dl className="grid grid-cols-3 gap-2 px-4 py-3">
        <ProjectMetric
          label={t('campaignQuality.qualified')}
          value={measured ? qualified : null}
          hint={measured ? `${rate}%` : undefined}
          to={`/leads?project_id=${project.id}&qualification_status=qualified`}
          testId="project-qualified"
        />
        <ProjectMetric
          label={t('campaignQuality.appointments')}
          value={measured ? appointments : null}
          to={`/leads?project_id=${project.id}&status[]=appointment`}
        />
        <ProjectMetric
          label={t('campaignQuality.won')}
          value={measured ? won : null}
          to={`/leads?project_id=${project.id}&status[]=won`}
        />
      </dl>

      {/*
        What needs somebody, and only that. A card that lists four things that
        are fine is a card nobody reads; when nothing is waiting it says so in
        one quiet line, which is the answer a manager is glad to get.
      */}
      <div className="flex flex-wrap items-center gap-1.5 border-t border-[var(--color-line)] px-4 py-2.5" data-testid="project-attention">
        {(metrics?.priority ?? 0) > 0 && (
          <AttentionChip tone="danger" icon={<Star className="size-3 fill-current" />} to={`/leads?project_id=${project.id}&priority=1`}>
            {t('projects.attention.priority', { count: metrics?.priority })}
          </AttentionChip>
        )}
        {(metrics?.awaiting_contact ?? 0) > 0 && (
          <AttentionChip tone="danger" icon={<AlarmClock className="size-3" />} to={`/leads?project_id=${project.id}&awaiting_contact=1`}>
            {t('projects.attention.awaiting', { count: metrics?.awaiting_contact })}
          </AttentionChip>
        )}
        {(metrics?.hot ?? 0) > 0 && (
          <AttentionChip tone="warning" icon={<Flame className="size-3" />} to={`/leads?project_id=${project.id}&temperature[]=hot`}>
            {t('projects.attention.hot', { count: metrics?.hot })}
          </AttentionChip>
        )}
        {!(metrics?.priority || metrics?.awaiting_contact || metrics?.hot) && (
          <span className="t-caption">{t('projects.attention.none')}</span>
        )}

        <span className="ms-auto flex items-center gap-3 text-[0.8125rem] text-[var(--color-ink-subtle)]">
          <Link to={`/projects/${project.id}`} className="hover:text-[var(--brand)]" data-testid="project-files-count">
            {t('projects.filesCount', { count: metrics?.files ?? 0 })}
          </Link>
          <Link to={`/projects/${project.id}`} className="hover:text-[var(--brand)]">
            {t('projects.questionsCount', { count: metrics?.questions ?? 0 })}
          </Link>
        </span>
      </div>
    </article>
  )
}

function ProjectMetric({
  label,
  value,
  hint,
  to,
  testId,
}: {
  label: string
  value: number | null
  hint?: string
  to: string
  testId?: string
}) {
  const { i18n } = useTranslation()

  return (
    <Link
      to={to}
      data-testid={testId}
      className="rounded-[var(--radius-control)] px-2 py-1.5 transition-colors hover:bg-[var(--color-surface-sunken)]"
    >
      <dt className="t-caption truncate text-[0.8125rem]">{label}</dt>
      <dd className="mt-0.5 flex items-baseline gap-1.5">
        <span className="t-metric-sm">{value === null ? '—' : formatNumber(value, i18n.language)}</span>
        {hint && (
          <span className="tabular text-[0.8125rem] text-[var(--color-ink-subtle)]" dir="ltr">
            {hint}
          </span>
        )}
      </dd>
    </Link>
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
        'pressable inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[0.875rem] font-medium',
        tone === 'danger'
          ? 'bg-[color-mix(in_srgb,var(--color-danger)_12%,transparent)] text-[var(--color-danger)]'
          : 'bg-[color-mix(in_srgb,var(--color-warning)_14%,transparent)] text-[var(--color-warning)]',
      )}
    >
      {icon}
      {children}
    </Link>
  )
}

/** The portfolio in one row: four totals and a donut of leads by project. */
function ProjectsSummary({ projects, metrics }: { projects: Project[]; metrics: ProjectMetrics[] }) {
  const { t, i18n } = useTranslation()
  const sum = (key: 'leads' | 'qualified' | 'appointments' | 'won') => metrics.reduce((total, row) => total + (row[key] ?? 0), 0)
  const names = new Map(projects.map((p) => [p.id, p]))
  const segments: DonutSegment[] = metrics
    .filter((row) => row.leads > 0)
    .map((row, index) => ({
      key: row.id,
      label: names.get(row.id)?.name ?? '—',
      value: row.leads,
      color: names.get(row.id)?.company?.color ?? brandRamp(Math.max(3, metrics.length))[index % Math.max(3, metrics.length)],
      href: `/projects/${row.id}`,
    }))

  return (
    <div className="mb-3 grid gap-3 lg:grid-cols-12" data-testid="projects-summary">
      <div className="grid min-w-0 grid-cols-2 gap-3 lg:col-span-7 [&>*]:min-w-0">
        <KpiCard label={t('projects.summary.leads')} icon={Users} value={formatNumber(sum('leads'), i18n.language)} />
        <KpiCard label={t('projects.summary.qualified')} icon={Target} tone="good" value={formatNumber(sum('qualified'), i18n.language)} />
        <KpiCard label={t('projects.summary.appointments')} icon={CalendarCheck} tone="warn" value={formatNumber(sum('appointments'), i18n.language)} />
        <KpiCard label={t('projects.summary.won')} icon={Trophy} tone="good" value={formatNumber(sum('won'), i18n.language)} />
      </div>
      <Card className="min-w-0 lg:col-span-5">
        <CardBody>
          <h2 className="t-card-title mb-3">{t('projects.summary.byProject')}</h2>
          <Donut size={128} thickness={15} legend="side" segments={segments} centerValue={formatNumber(sum('leads'), i18n.language)} testId="projects-donut" />
        </CardBody>
      </Card>
    </div>
  )
}
