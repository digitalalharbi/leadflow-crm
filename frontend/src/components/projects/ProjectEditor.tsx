import { useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Hint } from '@/components/boards/Hint'
import { FilterChips, OptionChips } from '@/components/boards/FilterChips'
import { Button, Drawer, Input } from '@/components/ui'
import { apiPatch, apiPost, ApiError } from '@/lib/api'
import { useCompanies } from '@/features/companies'
import { fetchAssignableUsers } from '@/features/leads'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { cn } from '@/lib/cn'
import type { Project } from '@/types/api'

const EMPTY = { name: '', developer_name: '', location: '', starting_price: '', status: 'active' }

/**
 * The one project form: name, company, developer, place, starting price, status and team. The projects screen opens it
 * in a drawer; the project page's settings tab shows the same form inline. One definition, so the two can never drift.
 */
export function ProjectEditor({ project, variant, onClose, onSaved }: { project: Project | null; variant: 'drawer' | 'inline'; onClose?: () => void; onSaved?: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const editing = project

  const [form, setForm] = useState(() => editing
    ? { name: editing.name, developer_name: editing.developer_name ?? '', location: editing.location ?? '', starting_price: editing.starting_price?.toString() ?? '', status: editing.status as string }
    : EMPTY)
  const [team, setTeam] = useState<string[]>(() => (editing?.team ?? []).map((member) => member.id))
  const [companyId, setCompanyId] = useState(() => editing?.company?.id ?? '')
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})
  const { data: companyData } = useCompanies()

  // Only people a lead can actually be given to.
  const { data: assignees = [] } = useQuery({ queryKey: ['assignable-users'], queryFn: fetchAssignableUsers })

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
      void queryClient.invalidateQueries({ queryKey: ['project'] })
      toast(t('settings.saved'), 'success')
      onSaved?.()
      onClose?.()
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

  function handleSubmit(event: FormEvent) {
    event.preventDefault()
    setFieldErrors({})
    mutation.mutate()
  }

  const formEl = (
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
  )

  if (variant === 'inline') {
    return (
      <div className="space-y-4" data-testid="project-settings">
        {formEl}
        <div className="flex justify-end">
          <Button type="submit" form="project-form" loading={mutation.isPending} data-testid="project-settings-save">{t('common.save')}</Button>
        </div>
      </div>
    )
  }

  return (
    <Drawer
      open
      onClose={() => onClose?.()}
      testId="project-drawer"
      title={editing ? t('common.edit') : t('projects.addProject')}
      footer={
        <>
          <Button variant="ghost" onClick={() => onClose?.()}>{t('common.cancel')}</Button>
          <Button type="submit" form="project-form" loading={mutation.isPending}>{t('common.save')}</Button>
        </>
      }
    >
      {formEl}
    </Drawer>
  )
}
