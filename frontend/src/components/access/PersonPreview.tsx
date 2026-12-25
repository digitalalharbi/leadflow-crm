import { useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { EyeOff, ShieldCheck, SlidersHorizontal, UserSearch } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { SeenBoard } from '@/components/access/SeenBoard'
import { BoardCard, BoardGrid, Button, EmptyState, MetricPill, Skeleton } from '@/components/ui'
import { fetchEffective, type AccessState } from '@/features/access'
import { fetchAssignableUsers, projectListQuery } from '@/features/leads'

/** Two letters of a name for the person's mark. */
const initials = (name: string) => name.trim().split(/\s+/).slice(0, 2).map((p) => p[0] ?? '').join('').toUpperCase()

/**
 * "What does this person see": the team as cards, pick one (and, if you like, one project) and the board shows their
 * real access — the answer comes from the server's own resolver, the same one that guards every request, so the preview
 * can never promise more than the person gets. From the answer there is one step to the rules that shaped it.
 */
export function PersonPreview({ state, onOverride }: { state: AccessState; onOverride?: (userId: string) => void }) {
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

  const people = users.data ?? []
  const held = useMemo(() => new Set(effective.data?.permissions ?? []), [effective.data])
  const hidden = effective.data?.hidden_elements ?? []
  const roleLabel = effective.data?.role ? t(`roles.${effective.data.role}`, { defaultValue: state.roles.find((r) => r.key === effective.data?.role)?.name ?? effective.data.role }) : null
  const seen = state.resources.filter((r) => held.has(`${r}.view`)).length
  const personal = state.users.find((u) => u.id === userId)?.rules.length ?? 0
  const scope = [{ key: '', label: t('permBoard.allProjects') }, ...(projects.data ?? []).map((p) => ({ key: p.id, label: p.name }))]

  return (
    <div className="space-y-3" data-testid="person-preview">
      {users.isLoading ? <Skeleton className="h-20" /> : people.length === 0 ? (
        <EmptyState icon={<UserSearch className="size-6" />} title={t('permBoard.pickPerson')} />
      ) : (
        <BoardGrid fill min="11rem" testId="preview-person">
          {people.map((u) => (
            <BoardCard
              key={u.id}
              testId={`preview-person-${u.id}`}
              openTestId={`preview-person-open-${u.id}`}
              wholeCard
              active={u.id === userId}
              tone={u.id === userId ? 'brand' : 'neutral'}
              title={u.name}
              subtitle={u.role ? t(`roles.${u.role}`, { defaultValue: u.role }) : undefined}
              mark={<span aria-hidden className="grid size-8 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[0.8125rem] font-bold">{initials(u.name)}</span>}
              onOpen={() => setUserId(u.id === userId ? '' : u.id)}
            />
          ))}
        </BoardGrid>
      )}

      {(projects.data?.length ?? 0) > 0 && <OptionChips label={t('access.project')} testId="preview-project" value={projectId} options={scope} onChange={setProjectId} />}

      {userId !== '' && (effective.isLoading ? (
        <Skeleton className="h-24" />
      ) : effective.data ? (
        <BoardCard
          testId="preview-result"
          tone="brand"
          icon={ShieldCheck}
          title={people.find((p) => p.id === userId)?.name ?? '—'}
          badge={roleLabel ? <span data-testid="preview-role" className="rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium">{roleLabel}</span> : undefined}
          what={t('permBoard.sees')}
          whatValue={`${seen}/${state.resources.length}`}
          whatIcon={ShieldCheck}
          decision={hidden.length > 0 ? t('permBoard.hiddenEls') : t('access.state.default')}
          decisionIcon={hidden.length > 0 ? EyeOff : SlidersHorizontal}
          foot={onOverride ? <Button size="sm" variant="outline" icon={<SlidersHorizontal className="size-4" />} onClick={() => onOverride(userId)} data-testid="preview-override">{t('access.tabOverrides')}</Button> : undefined}
        >
          <div className="flex flex-wrap gap-1.5">
            <MetricPill testId="preview-seen-count" label={t('permBoard.sees')} value={seen} tone="good" />
            <MetricPill testId="preview-hidden-count" label={t('permBoard.hiddenEls')} value={hidden.length} tone={hidden.length > 0 ? 'warn' : 'neutral'} />
            <MetricPill testId="preview-rules-count" label={t('access.tabOverrides')} value={personal} />
          </div>
          <SeenBoard resources={state.resources} held={held} hidden={hidden} testId="preview-seen" />
        </BoardCard>
      ) : (
        <p className="text-[var(--color-ink-subtle)]">—</p>
      ))}
    </div>
  )
}
