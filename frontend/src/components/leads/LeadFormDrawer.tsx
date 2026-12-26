import { useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { ApiError } from '@/lib/api'
import { createLead, fetchAssignableUsers, projectListQuery, updateLead } from '@/features/leads'
import type { Lead } from '@/types/api'
import { can, useAuth } from '@/stores/auth'
import { sees } from '@/lib/permissions'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { Button, Drawer, Input, ChoiceSelect } from '@/components/ui'

/**
 * The new-lead form, and the same form for correcting one.
 *
 * A drawer rather than a centred dialog: it is eight fields, not a question, and
 * it opens over the list somebody was already reading. The list keeps its scroll
 * position and its filters underneath, which matters because the usual reason to
 * add a lead by hand is that you just looked for them and they were not there.
 */
export function LeadFormDrawer({ open, onClose, lead }: { open: boolean; onClose: () => void; lead?: Lead }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const user = useAuth((s) => s.user)
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [form, setForm] = useState({
    full_name: lead?.full_name ?? '',
    phone: lead?.phone ?? '',
    email: lead?.email ?? '',
    city: lead?.city ?? '',
    project_id: lead?.project?.id ?? '',
    assigned_to: '',
    budget_max: lead?.budget_max != null ? String(lead.budget_max) : '',
    preferred_property_type: lead?.preferred_property_type ?? '',
  })
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})

  const { data: projects = [] } = useQuery({ ...projectListQuery, enabled: open })
  const { data: users = [] } = useQuery({
    queryKey: ['assignable-users'],
    queryFn: fetchAssignableUsers,
    enabled: open && can.assignLeads(user),
  })

  const mutation = useMutation({
    mutationFn: () =>
      lead
        ? updateLead(lead.id, {
            full_name: form.full_name,
            phone: form.phone || null,
            email: form.email || null,
            city: form.city || null,
            project_id: form.project_id || null,
            budget_max: form.budget_max ? Number(form.budget_max) : null,
            preferred_property_type: form.preferred_property_type || null,
          }).then((updated) => ({ lead: updated.lead, restored: false, duplicate: false }))
        : createLead({
        full_name: form.full_name,
        phone: form.phone || undefined,
        email: form.email || undefined,
        city: form.city || undefined,
        project_id: form.project_id || undefined,
        assigned_to: form.assigned_to || undefined,
        budget_max: form.budget_max ? Number(form.budget_max) : undefined,
        preferred_property_type: form.preferred_property_type || undefined,
      }),
    onSuccess: (result) => {
      void queryClient.invalidateQueries({ queryKey: ['leads'] })

      if (lead) {
        void queryClient.invalidateQueries({ queryKey: ['lead', lead.id] })
        toast(t('common.saved'), 'success')
        onClose()

        return
      }
      void queryClient.invalidateQueries({ queryKey: ['dashboard'] })

      /*
       * A returning phone number is not an error — say plainly what happened,
       * and say which of the two things happened. "This number already exists"
       * is reasonable about a lead the reader can see in the list, and
       * baffling about one they deleted.
       */
      const notice = result.restored
        ? 'leads.restoredNotice'
        : result.duplicate
          ? 'leads.duplicateNotice'
          : 'leads.createdSuccess'

      toast(t(notice), result.duplicate ? 'info' : 'success')
      reset()
      onClose()
    },
    onError: (error) => {
      if (error instanceof ApiError && error.status === 422 && error.errors) {
        const next: Record<string, string> = {}
        for (const [field, messages] of Object.entries(error.errors)) {
          if (messages[0]) next[field] = messages[0]
        }
        setFieldErrors(next)
      } else {
        toast(translateError(error), 'error')
      }
    },
  })

  function reset() {
    setForm({
      full_name: '', phone: '', email: '', city: '',
      project_id: '', assigned_to: '', budget_max: '', preferred_property_type: '',
    })
    setFieldErrors({})
  }

  function handleSubmit(event: FormEvent) {
    event.preventDefault()
    setFieldErrors({})
    mutation.mutate()
  }

  return (
    <Drawer
      testId="lead-form-drawer"
      open={open}
      onClose={() => {
        reset()
        onClose()
      }}
      title={lead ? t('leadView.edit') : t('leads.addLead')}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>{t('common.cancel')}</Button>
          <Button type="submit" form="lead-form" loading={mutation.isPending} data-testid="save-lead">{lead ? t('common.save') : t('common.create')}</Button>
        </>
      }
    >
      <form id="lead-form" onSubmit={handleSubmit} className="space-y-4" noValidate>
        <Input
          required
          label={t('leads.name')}
          value={form.full_name}
          error={fieldErrors.full_name}
          onChange={(e) => setForm((prev) => ({ ...prev, full_name: e.target.value }))}
        />

        <div className="grid gap-4 sm:grid-cols-2">
          <Input
            dir="ltr"
            inputMode="tel"
            label={t('leads.phone')}
            placeholder="05xxxxxxxx"
            value={form.phone}
            error={fieldErrors.phone}
            onChange={(e) => setForm((prev) => ({ ...prev, phone: e.target.value }))}
          />
          <Input
            dir="ltr"
            type="email"
            label={t('leads.email')}
            hint={t('common.optional')}
            value={form.email}
            error={fieldErrors.email}
            onChange={(e) => setForm((prev) => ({ ...prev, email: e.target.value }))}
          />
        </div>

        <div className="grid gap-4 sm:grid-cols-2">
          <Input
            label={t('leads.city')}
            hint={t('common.optional')}
            value={form.city}
            onChange={(e) => setForm((prev) => ({ ...prev, city: e.target.value }))}
          />
          <ChoiceSelect
            label={t('leads.project')}
            hint={t('common.optional')}
            value={form.project_id}
            onChange={(e) => setForm((prev) => ({ ...prev, project_id: e.target.value }))}
          >
            <option value="">{t('leads.selectProject')}</option>
            {projects.map((p) => (
              <option key={p.id} value={p.id}>{p.name}</option>
            ))}
          </ChoiceSelect>
        </div>

        <div className="grid gap-4 sm:grid-cols-2">
          <Input
            dir="ltr"
            inputMode="numeric"
            label={t('leads.budget')}
            hint={t('common.optional')}
            value={form.budget_max}
            error={fieldErrors.budget_max}
            onChange={(e) => setForm((prev) => ({ ...prev, budget_max: e.target.value }))}
          />
          {sees(user, 'field.property_type') && (
            <Input
              label={t('leads.propertyType')}
              hint={t('common.optional')}
              value={form.preferred_property_type}
              onChange={(e) => setForm((prev) => ({ ...prev, preferred_property_type: e.target.value }))}
            />
          )}
        </div>

        {!lead && can.assignLeads(user) && (
          <ChoiceSelect
            label={t('leads.assignedTo')}
            hint={t('common.optional')}
            value={form.assigned_to}
            onChange={(e) => setForm((prev) => ({ ...prev, assigned_to: e.target.value }))}
          >
            <option value="">{t('leads.selectAssignee')}</option>
            {users.map((u) => (
              <option key={u.id} value={u.id}>{u.name}</option>
            ))}
          </ChoiceSelect>
        )}
      </form>
    </Drawer>
  )
}
