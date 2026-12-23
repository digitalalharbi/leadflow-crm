import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { UserSearch } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { SeenBoard } from '@/components/access/SeenBoard'
import { OptionPicker } from '@/components/ui/OptionPicker'
import { Badge, Card, CardBody, Skeleton } from '@/components/ui'
import { fetchEffective, type AccessState } from '@/features/access'
import { fetchAssignableUsers, projectListQuery } from '@/features/leads'

/**
 * "What does this person see": pick a person (and, if you like, one project) and the board shows
 * their real access — the answer comes from the server's own resolver, the same one that guards
 * every request, so the preview can never promise more than the person gets.
 */
export function PersonPreview({ state }: { state: AccessState }) {
  const { t } = useTranslation()
  const [userId, setUserId] = useState('')
  const [projectId, setProjectId] = useState('')
  const users = useQuery({ queryKey: ['assignable-users'], queryFn: fetchAssignableUsers })
  const projects = useQuery({ ...projectListQuery })
  const effective = useQuery({
    queryKey: ['access-effective', userId, projectId, state],
    queryFn: () => fetchEffective(userId, projectId || undefined),
    enabled: userId !== '',
  })

  const people = useMemo(() => (users.data ?? []).map((u) => ({ key: u.id, label: u.name })), [users.data])
  const scope = useMemo(() => [{ key: '', label: t('permBoard.allProjects') }, ...(projects.data ?? []).map((p) => ({ key: p.id, label: p.name }))], [projects.data, t])
  const held = useMemo(() => new Set(effective.data?.permissions ?? []), [effective.data])
  const roleLabel = effective.data ? t(`roles.${effective.data.role}`, { defaultValue: state.roles.find((r) => r.key === effective.data?.role)?.name ?? effective.data.role }) : null

  return (
    <Card>
      <CardBody className="space-y-4" data-testid="person-preview">
        <div className="grid gap-3 sm:grid-cols-2">
          <OptionPicker label={t('permBoard.person')} testId="preview-person" value={userId} options={people} onChange={setUserId} placeholder={t('permBoard.pickPerson')} />
          <OptionPicker label={t('access.project')} testId="preview-project" value={projectId} options={scope} onChange={setProjectId} />
        </div>

        {userId === '' ? (
          <p className="flex items-center gap-2 py-6 text-[var(--color-ink-subtle)]"><UserSearch aria-hidden className="size-5" />—</p>
        ) : effective.isLoading ? (
          <Skeleton className="h-24" />
        ) : effective.data ? (
          <div className="space-y-3">
            <div className="flex flex-wrap items-center gap-2">
              <span className="t-caption">{t('users.role')}</span>
              <Badge tone="info" testId="preview-role">{roleLabel}</Badge>
            </div>
            <SeenBoard resources={state.resources} held={held} hidden={effective.data.hidden_elements} testId="preview-seen" />
          </div>
        ) : (
          <p className="text-[var(--color-ink-subtle)]">—</p>
        )}
      </CardBody>
    </Card>
  )
}
