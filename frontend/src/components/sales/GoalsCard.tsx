import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Target, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Button, Card, CompactList, CompactRow } from '@/components/ui'
import { fetchAssignableUsers } from '@/features/leads'
import { fetchSalesGoals, removeSalesGoal, setSalesGoal, type GoalMetric, type SalesGoal } from '@/features/workspace360'
import { can, useAuth } from '@/stores/auth'
import { formatNumber } from '@/lib/formatNumber'
import { isExternal } from '@/lib/permissions'

/**
 * This month's goals and how far each has got. The achieved figure is counted by the server from leads that were won
 * in the month, never typed. A manager sets or removes a goal (the team's, or one person's); a rep sees only their own.
 */
export function GoalsCard() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const queryClient = useQueryClient()
  const manager = can.seeAllLeads(user)
  // A partner window has no goals at all: the server refuses it, so it is never asked.
  const external = isExternal(user)
  const period = new Date().toISOString().slice(0, 7)
  const goals = useQuery({ queryKey: ['sales-goals', period], queryFn: fetchSalesGoals, enabled: !external })
  const people = useQuery({ queryKey: ['assignable-users'], queryFn: fetchAssignableUsers, enabled: manager && !external })
  const [metric, setMetric] = useState<GoalMetric>('won')
  const [who, setWho] = useState('')
  const [target, setTarget] = useState('')
  const refresh = () => void queryClient.invalidateQueries({ queryKey: ['sales-goals'] })
  const save = useMutation({
    mutationFn: () => setSalesGoal({ period, metric, target: Number(target), ...(who ? { user: who } : {}) }),
    onSuccess: () => { setTarget(''); refresh() },
  })
  const remove = useMutation({ mutationFn: removeSalesGoal, onSuccess: refresh })

  const list = goals.data ?? []
  if (external || (!manager && list.length === 0)) return null
  const valid = Number(target) >= 1 && Number.isInteger(Number(target))

  return (
    <Card className="mb-4" data-testid="sales-goals">
      <div className="flex items-center gap-1.5 px-3 pt-3 text-[0.9375rem] font-semibold"><Target className="size-4 text-[var(--brand)]" aria-hidden />{t('salesGoals.title')}</div>
      {list.length === 0 ? (
        <p className="px-3 py-2 text-[0.875rem] text-[var(--color-ink-muted)]" data-testid="sales-goals-empty">{t('salesGoals.none')}</p>
      ) : (
        <CompactList testId="sales-goals-list">
          {list.map((g) => <GoalRow key={g.id} goal={g} manager={manager} onRemove={() => remove.mutate(g.id)} />)}
        </CompactList>
      )}
      {manager && (
        <div className="flex flex-wrap items-center gap-2 border-t border-[var(--color-border)] px-3 py-2" data-testid="sales-goal-form">
          <OptionChips label={t('salesGoals.metric')} testId="goal-metric" value={metric} onChange={(k) => setMetric(k as GoalMetric)} options={[{ key: 'won', label: t('salesGoals.won') }, { key: 'revenue', label: t('salesGoals.revenue') }]} />
          <OptionChips label={t('salesGoals.who')} testId="goal-who" value={who} onChange={setWho} options={[{ key: '', label: t('salesGoals.team') }, ...(people.data ?? []).map((p) => ({ key: p.id, label: p.name }))]} />
          <input inputMode="numeric" aria-label={t('salesGoals.target')} data-testid="goal-target" value={target} onChange={(e) => setTarget(e.target.value.replace(/\D/g, ''))} className="field w-24" placeholder={t('salesGoals.target')} />
          <Button size="sm" disabled={!valid || save.isPending} onClick={() => save.mutate()} data-testid="goal-save">{t('salesGoals.save')}</Button>
        </div>
      )}
    </Card>
  )
}

function GoalRow({ goal, manager, onRemove }: { goal: SalesGoal; manager: boolean; onRemove: () => void }) {
  const { t } = useTranslation()
  const pct = Math.min(100, Math.round(goal.percent))
  const tone = goal.on_pace === false ? 'bad' : goal.percent >= 100 ? 'good' : 'brand'
  const unit = goal.metric === 'won' ? t('salesGoals.dealsUnit') : t('salesGoals.sar')

  return (
    <CompactRow
      testId={`goal-${goal.id}`}
      tone={tone}
      mark={goal.on_pace === false ? t('salesGoals.behind') : t('salesGoals.onTrack')}
      title={`${goal.user?.name ?? t('salesGoals.team')} — ${goal.metric === 'won' ? t('salesGoals.won') : t('salesGoals.revenue')}`}
      subtitle={goal.needed_per_day != null ? t('salesGoals.needed', { n: formatNumber(goal.needed_per_day), days: goal.days_left ?? 0 }) : undefined}
      figure={`${formatNumber(goal.achieved)}/${formatNumber(goal.target)}`}
      action={manager ? <button type="button" aria-label={t('salesGoals.remove')} title={t('salesGoals.remove')} onClick={onRemove} className="pressable grid size-7 place-items-center rounded-full"><Trash2 className="size-3.5" aria-hidden /></button> : undefined}
    >
      <span className="hidden h-1.5 w-20 shrink-0 overflow-hidden rounded-full bg-[var(--color-chrome-fill)] sm:block" aria-hidden title={`${pct}% ${unit}`}><span className="block h-full bg-[var(--brand)]" style={{ width: `${pct}%` }} /></span>
    </CompactRow>
  )
}
