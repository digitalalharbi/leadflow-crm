import { useState, type FormEvent } from 'react'
import { HOME } from '@/lib/routes'
import { useNavigate } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowUpLeft, Building, Flame, Plus, Trophy, Users2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import {
  COMPANIES_KEY, createCompany, deleteCompany, fetchCompanies, setCompanyMembers, updateCompany,
  type Company, type CompanyMetrics,
} from '@/features/companies'
import { fetchAssignableUsers } from '@/features/leads'
import { ApiError } from '@/lib/api'
import { useAuth, can } from '@/stores/auth'
import { useCompany } from '@/stores/company'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { formatNumber } from '@/lib/format'
import {
  BoardCard, BoardGrid, Button, Card, CardBody, Drawer, EmptyState, ErrorState, Input, MetricPill, PageHeader, Skeleton, Textarea,
} from '@/components/ui'
import { RankedRingBoard, type RankedRow } from '@/components/boards'
import { cn } from '@/lib/cn'
import { Hint } from '@/components/boards/Hint'

/** The colours a company in a holding can be marked with: the identity's own, so a holding reads as one family. Emerald first. */
const SWATCHES = ['#1D5E52', '#2E7D6E', '#3A6F95', '#B38A55', '#84612F', '#9E3B30', '#133B34', '#5B6662']

/**
 * The holding, as the businesses inside it.
 *
 * Each card answers "how is this company doing" without opening it — open
 * leads, hot, won, conversion — and is itself the way in: choosing it scopes
 * every screen in the product to that company, which is what a holding's
 * manager actually does with this page.
 */
export function CompaniesPage() {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const user = useAuth((s) => s.user)
  const select = useCompany((s) => s.select)
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const admin = can.manageTenant(user)

  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: [...COMPANIES_KEY, 'all'],
    queryFn: () => fetchCompanies(true),
  })
  const { data: people = [] } = useQuery({ queryKey: ['assignable-users'], queryFn: fetchAssignableUsers, enabled: admin })

  const [editing, setEditing] = useState<Company | null>(null)
  const [open, setOpen] = useState(false)
  const [allShown, setAllShown] = useState(false)
  const [form, setForm] = useState({ name: '', description: '', color: SWATCHES[0], is_active: true })
  const [members, setMembers] = useState<string[]>([])
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: COMPANIES_KEY })
    void queryClient.invalidateQueries({ queryKey: ['projects'] })
  }

  const save = useMutation({
    mutationFn: async () => {
      const payload = {
        name: form.name,
        description: form.description || null,
        color: form.color,
        is_active: form.is_active,
      }
      const { company } = editing ? await updateCompany(editing.id, payload) : await createCompany(payload)
      await setCompanyMembers(company.id, members)
    },
    onSuccess: () => {
      refresh()
      toast(t('common.saved'), 'success')
      close()
    },
    onError: (caught) => {
      if (caught instanceof ApiError && caught.status === 422 && caught.errors) {
        setFieldErrors(Object.fromEntries(Object.entries(caught.errors).map(([k, v]) => [k, v[0] ?? ''])))
      } else {
        toast(translateError(caught), 'error')
      }
    },
  })

  const remove = useMutation({
    mutationFn: () => deleteCompany(editing!.id),
    onSuccess: () => {
      refresh()
      toast(t('company.deleted'), 'success')
      close()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  function openCreate() {
    setEditing(null)
    setForm({ name: '', description: '', color: SWATCHES[0], is_active: true })
    setMembers([])
    setFieldErrors({})
    setOpen(true)
  }

  function openEdit(company: Company) {
    setEditing(company)
    setForm({
      name: company.name,
      description: company.description ?? '',
      color: company.color ?? SWATCHES[0],
      is_active: company.is_active,
    })
    setMembers((company.members ?? []).map((m) => m.id))
    setFieldErrors({})
    setOpen(true)
  }

  function close() {
    setOpen(false)
    setEditing(null)
  }

  function enter(company: Company) {
    select(company.id)
    void queryClient.invalidateQueries({ predicate: (query) => query.queryKey[0] !== 'companies' })
    navigate(HOME)
  }

  const companies = data?.companies ?? []
  const metrics = new Map((data?.metrics ?? []).map((row) => [row.id, row]))

  return (
    <>
      <PageHeader
        title={t('company.title')}
        subtitle={t('company.subtitle')}
        actions={
          admin ? (
            <Button icon={<Plus className="size-4" />} onClick={openCreate} data-testid="add-company">
              {t('company.add')}
            </Button>
          ) : undefined
        }
      />

      {isError ? (
        <Card><ErrorState message={translateError(error)} onRetry={() => void refetch()} /></Card>
      ) : isLoading ? (
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          {[0, 1, 2].map((i) => <Skeleton key={i} className="h-44" />)}
        </div>
      ) : companies.length === 0 ? (
        <Card>
          <EmptyState
            icon={<Building className="size-6" />}
            title={t('company.emptyTitle')}
            body={admin ? t('company.emptyAdmin') : t('company.emptyHint')}
            actions={admin ? <Button onClick={openCreate}>{t('company.add')}</Button> : undefined}
          />
        </Card>
      ) : (
        <>
        {companies.length > 1 && (
          <Card className="mb-3" data-testid="companies-board">
            <CardBody>
              {/* The holding side by side: one ring and ranked list; the chips choose the measure. */}
              <RankedRingBoard
                testId="companies-ranking"
                initialMetric="open"
                rows={companies.map((c): RankedRow => {
                  const m = metrics.get(c.id)
                  return {
                    key: c.id,
                    label: c.name,
                    color: c.color ?? 'var(--brand)',
                    values: { open: m?.open ?? 0, hot: m?.hot ?? 0, won: m?.won ?? 0, rate: m?.conversion_rate ?? null },
                  }
                })}
                metrics={[
                  { key: 'open', label: t('company.open'), format: (v) => formatNumber(v) },
                  { key: 'hot', label: t('company.hot'), format: (v) => formatNumber(v) },
                  { key: 'won', label: t('company.won'), format: (v) => formatNumber(v) },
                  { key: 'rate', label: t('company.conversion'), format: (v) => `${formatNumber(v)}%`, additive: false },
                ]}
              />
            </CardBody>
          </Card>
        )}
        <BoardGrid min="20rem" testId="company-grid">
          {companies.map((company, index) => (
            <CompanyCard
              key={company.id}
              className={!allShown && index >= 2 ? 'max-sm:!hidden' : undefined}
              company={company}
              metrics={metrics.get(company.id)}
              admin={admin}
              onEnter={() => enter(company)}
              onOpenDetail={() => navigate(`/companies/${company.id}`)}
              onEdit={() => openEdit(company)}
            />
          ))}
        </BoardGrid>
        {!allShown && companies.length > 2 && (
          <button type="button" onClick={() => setAllShown(true)} className="pressable min-h-11 w-full rounded-[var(--radius-control)] border border-[var(--color-line)] text-[0.875rem] font-semibold text-[var(--brand)] sm:hidden" data-testid="companies-more">
            {t('boards.more', { count: companies.length - 2 })}
          </button>
        )}
        </>
      )}

      <Drawer
        open={open}
        onClose={close}
        testId="company-drawer"
        title={editing ? t('common.edit') : t('company.add')}
        footer={
          <>
            {editing && (
              <Button
                variant="danger"
                className="me-auto"
                loading={remove.isPending}
                onClick={() => remove.mutate()}
                data-testid="delete-company"
              >
                {t('common.delete')}
              </Button>
            )}
            <Button variant="ghost" onClick={close}>{t('common.cancel')}</Button>
            <Button type="submit" form="company-form" loading={save.isPending} data-testid="save-company">
              {t('common.save')}
            </Button>
          </>
        }
      >
        <form
          id="company-form"
          className="space-y-4"
          noValidate
          onSubmit={(event: FormEvent) => {
            event.preventDefault()
            setFieldErrors({})
            save.mutate()
          }}
        >
          <Input
            required
            label={t('company.name')}
            value={form.name}
            error={fieldErrors.name}
            data-testid="company-name"
            onChange={(e) => setForm((p) => ({ ...p, name: e.target.value }))}
          />
          <Textarea
            rows={2}
            label={t('company.description')}
            hint={t('common.optional')}
            value={form.description}
            onChange={(e) => setForm((p) => ({ ...p, description: e.target.value }))}
          />

          <fieldset className="space-y-2">
            <legend className="t-small mb-1 font-medium">{t('company.color')}</legend>
            <div className="flex flex-wrap gap-2">
              {SWATCHES.map((swatch) => (
                <button
                  key={swatch}
                  type="button"
                  aria-label={swatch}
                  aria-pressed={form.color === swatch}
                  onClick={() => setForm((p) => ({ ...p, color: swatch }))}
                  className={cn(
                    'pressable size-7 rounded-full ring-offset-2 ring-offset-[var(--color-surface)]',
                    form.color === swatch && 'ring-2 ring-[var(--color-ink)]',
                  )}
                  style={{ background: swatch }}
                />
              ))}
            </div>
          </fieldset>

          <label className="flex items-center gap-2 text-[0.9375rem]">
            <input
              type="checkbox"
              checked={form.is_active}
              onChange={(e) => setForm((p) => ({ ...p, is_active: e.target.checked }))}
            />
            {t('company.active')}
          </label>

          {/* Who works here. Empty means nobody is held to it, which is how
              every workspace starts: people see what their role always let
              them see. */}
          <fieldset className="space-y-2">
            <legend className="t-small mb-1 font-medium">{t('company.members')} <Hint text={t('company.membersHint')} /></legend>
            <div className="flex flex-wrap gap-2" data-testid="company-members">
              {people.map((person) => {
                const chosen = members.includes(person.id)
                return (
                  <button
                    key={person.id}
                    type="button"
                    aria-pressed={chosen}
                    onClick={() =>
                      setMembers((previous) =>
                        chosen ? previous.filter((id) => id !== person.id) : [...previous, person.id],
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
          </fieldset>
        </form>
      </Drawer>
    </>
  )
}

function CompanyCard({
  company, metrics, admin, onEnter, onOpenDetail, onEdit, className,
}: {
  className?: string
  company: Company
  metrics?: CompanyMetrics
  admin: boolean
  onEnter: () => void
  onOpenDetail: () => void
  onEdit: () => void
}) {
  const { t } = useTranslation()
  const hot = metrics?.hot ?? 0
  const rate = metrics?.conversion_rate ?? null

  return (
    <BoardCard
      className={className}
      testId={`company-card-${company.id}`}
      title={company.name}
      icon={Building}
      tone={!company.is_active ? 'neutral' : hot > 0 ? 'warn' : 'good'}
      figure={metrics ? formatNumber(metrics.open) : '—'}
      share={rate}
      what={
        <div className="flex flex-wrap gap-1.5">
          <MetricPill icon={Users2} label={t('company.open')} value={metrics ? formatNumber(metrics.open) : null} />
          <MetricPill icon={Flame} label={t('company.hot')} tone={hot > 0 ? 'warn' : 'neutral'} value={metrics ? formatNumber(hot) : null} />
          <MetricPill icon={Trophy} label={t('company.won')} tone={(metrics?.won ?? 0) > 0 ? 'good' : 'neutral'} value={metrics ? formatNumber(metrics.won) : null} />
          <MetricPill label={t('company.conversion')} value={rate === null ? null : `${formatNumber(rate)}%`} />
        </div>
      }
      decision={
        <span className="block min-w-0 truncate" title={company.members?.map((m) => m.name).join('، ')}>
          {t('company.projectsCount', { count: company.projects_count ?? 0 })}
          {!company.is_active && <span className="ms-2">{t('company.inactive')}</span>}
          {company.members && company.members.length > 0 && <span className="contents opacity-70">{' '}{company.members.map((m) => m.name).join('، ')}</span>}
        </span>
      }
      foot={
        <>
          <Button variant="primary" size="sm" onClick={onOpenDetail} data-testid={`open-company-${company.id}`}>
            {t('company.detailOpen')}
          </Button>
          <Button variant="secondary" size="sm" onClick={onEnter} data-testid={`enter-company-${company.id}`}>
            {t('company.enter')}
            <ArrowUpLeft className="size-3.5 rtl:rotate-0 ltr:-scale-x-100" aria-hidden />
          </Button>
          {admin && (
            <Button size="sm" variant="ghost" onClick={onEdit} data-testid={`edit-company-${company.id}`}>
              {t('common.edit')}
            </Button>
          )}
        </>
      }
    />
  )
}
