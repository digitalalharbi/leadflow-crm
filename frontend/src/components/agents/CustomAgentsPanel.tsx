import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { ArrowRight, Bot, Check, CircleAlert, Info, Pause, Pencil, Play, Plus, RotateCw, Trash2, X, Zap } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody, EmptyState, Input, Modal, PendingBlock, Textarea } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import {
  createCustomAgent, deleteCustomAgent, runCustomAgent, setCustomAgentPaused, updateCustomAgent, useCustomAgentRuns, useCustomAgents,
  type CustomAgent, type CustomAgentInput, type CustomAgentRun, type CustomCadence, type CustomMode, type CustomTrigger,
} from '@/features/customAgents'
import { approveProposal, rejectProposal, type Proposal } from '@/features/proposals'
import { useAuth } from '@/stores/auth'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatDateTime } from '@/lib/format'
import { cn } from '@/lib/cn'

const BLANK: CustomAgentInput = { name: '', role: '', tools: ['analyze_campaigns'], trigger: 'manual', cadence: 'daily', hour: 9, weekday: 0, condition: 'bad_finding', mode: 'recommend' }

/**
 * The agents this workspace wrote: a name, a job in its own words, a few reads from a fixed list, when it runs and
 * whether it only recommends or also files proposals. Each one shows its run log with the outcome of every go, and can
 * be paused. The list of tools, the daily cap and "nothing changes without a person" are held by the server.
 */
export function CustomAgentsPanel() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const list = useCustomAgents()
  const [editing, setEditing] = useState<CustomAgent | 'new' | null>(null)
  const [selected, setSelected] = useState<string | null>(null)
  const [deleting, setDeleting] = useState<CustomAgent | null>(null)
  // Mirrors CustomAgentPolicy::manage — writing an agent decides what runs unattended, so it is an administrator's.
  const canWrite = user?.role === 'admin'

  if (list.isError || !list.data) return <PendingBlock failed={list.isError} onRetry={() => void list.refetch()} />

  const { agents, limits } = list.data
  const open = agents.find((a) => a.id === selected) ?? agents[0] ?? null

  return (
    <div className="space-y-3" data-testid="custom-agents">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-[0.9375rem] text-[var(--color-ink-muted)]">{t('agents.custom.hint', { max: limits.agents, runs: limits.daily_runs })}</p>
        {canWrite && (
          <Button size="sm" icon={<Plus className="size-4" />} disabled={agents.length >= limits.agents} onClick={() => setEditing('new')} data-testid="custom-agent-new">
            {t('agents.custom.new')}
          </Button>
        )}
      </div>

      {agents.length === 0 ? (
        <Card>
          <EmptyState
            icon={<Bot className="size-6" aria-hidden />}
            title={t('agents.custom.emptyTitle')}
            body={t('agents.custom.emptyBody')}
            actions={canWrite ? <Button icon={<Plus className="size-4" />} onClick={() => setEditing('new')}>{t('agents.custom.new')}</Button> : undefined}
          />
        </Card>
      ) : (
        <div className="grid gap-3 lg:grid-cols-12">
          <Card className="self-start overflow-hidden lg:col-span-5"><ul className="divide-y divide-[var(--color-border)]">
            {agents.map((agent) => (
              <AgentCard key={agent.id} agent={agent} active={open?.id === agent.id} canWrite={canWrite} dailyRuns={limits.daily_runs} onOpen={() => setSelected(agent.id)} onEdit={() => setEditing(agent)} onDelete={() => setDeleting(agent)} />
            ))}
          </ul></Card>
          <div className="lg:col-span-7">{open && <RunLog agent={open} canWrite={canWrite} />}</div>
        </div>
      )}

      {editing && <AgentForm key={editing === 'new' ? 'new' : editing.id} agent={editing === 'new' ? null : editing} tools={list.data.tools} conditions={list.data.conditions} onClose={() => setEditing(null)} />}
      {deleting && <DeleteAgent agent={deleting} onClose={() => setDeleting(null)} onDeleted={() => { if (selected === deleting.id) setSelected(null) }} />}
    </div>
  )
}

function AgentCard({ agent, active, canWrite, dailyRuns, onOpen, onEdit, onDelete }: {
  agent: CustomAgent; active: boolean; canWrite: boolean; dailyRuns: number; onOpen: () => void; onEdit: () => void; onDelete: () => void
}) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['custom-agents'] })
    void queryClient.invalidateQueries({ queryKey: ['custom-agent-runs', agent.id] })
  }
  const pause = useMutation({ mutationFn: () => setCustomAgentPaused(agent.id, !agent.is_paused), onSuccess: refresh, onError: (e) => toast(translateError(e), 'error') })
  const run = useMutation({
    mutationFn: () => runCustomAgent(agent.id),
    onSuccess: ({ run: result }) => { refresh(); onOpen(); toast(outcomeText(t, result), result.outcome === 'failed' || result.outcome === 'skipped' ? 'error' : 'success') },
    onError: (e) => toast(translateError(e), 'error'),
  })

  const failedLast = agent.last_outcome === 'failed'

  return (
    <li className={cn('flex flex-wrap items-center gap-x-2.5 gap-y-1 px-3 py-2.5', active && 'bg-[var(--brand-soft)]')} data-testid={`custom-agent-${agent.name}`} data-paused={agent.is_paused}>
      <button type="button" className="flex min-w-0 flex-1 basis-44 items-center gap-2 text-start" onClick={onOpen} aria-pressed={active}>
        <Bot className="size-4 shrink-0 text-[var(--brand)]" aria-hidden />
        <span className="min-w-0 flex-1">
          <span className="block truncate text-[0.9375rem] font-semibold" title={agent.name} dir="auto">{agent.name}</span>
          <span className="block truncate text-[0.8125rem] text-[var(--color-ink-muted)]" title={agent.role} dir="auto">{agent.role}</span>
        </span>
      </button>
      <span className="flex shrink-0 flex-wrap items-center gap-1 text-[0.8125rem]">
        <Chip tone={agent.is_paused ? 'warn' : 'ok'}>{agent.is_paused ? t('agents.custom.paused') : t('agents.custom.active')}</Chip>
        <Chip>{triggerText(t, agent)}</Chip>
        <Chip tone={agent.mode === 'auto' ? 'warn' : undefined}>{t(`agents.custom.mode.${agent.mode}`)}</Chip>
        <span className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[var(--color-ink-muted)]" title={agent.tools.map((tool) => t(`agentChat.tool.${tool}`)).join(' · ')}>{agent.tools.length} {t('agents.custom.toolsShort')}</span>
      </span>
      <span className={cn('min-w-0 shrink basis-44 truncate text-[0.8125rem]', failedLast ? 'font-semibold text-[var(--color-danger)]' : 'text-[var(--color-ink-subtle)]')} title={agent.last_run_at ? formatDateTime(agent.last_run_at, i18n.language) : undefined}>
        {agent.last_run_at ? t('agents.custom.lastRun', { when: formatDateTime(agent.last_run_at, i18n.language), outcome: t(`agents.custom.outcome.${agent.last_outcome ?? 'ok'}`) }) : t('agents.custom.neverRan')}
        {' · '}{t('agents.custom.today', { n: agent.runs_today, max: dailyRuns })}
      </span>
      {canWrite && (
        <span className="flex shrink-0 items-center gap-0.5">
          <Button size="icon" variant="ghost" aria-label={t('agents.custom.run')} title={t('agents.custom.run')} icon={<Play className="size-4" />} loading={run.isPending} onClick={() => run.mutate()} data-testid="custom-agent-run" />
          <Button size="icon" variant="ghost" aria-label={agent.is_paused ? t('agents.custom.resume') : t('agents.custom.pause')} title={agent.is_paused ? t('agents.custom.resume') : t('agents.custom.pause')} icon={agent.is_paused ? <Zap className="size-4" /> : <Pause className="size-4" />} loading={pause.isPending} onClick={() => pause.mutate()} data-testid="custom-agent-pause" />
          <Button size="icon" variant="ghost" aria-label={t('common.edit')} icon={<Pencil className="size-4" />} onClick={onEdit} />
          <Button size="icon" variant="ghost" aria-label={t('common.delete')} icon={<Trash2 className="size-4" />} onClick={onDelete} />
        </span>
      )}
    </li>
  )
}

function RunLog({ agent, canWrite }: { agent: CustomAgent; canWrite: boolean }) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const runs = useCustomAgentRuns(agent.id)
  const retry = useMutation({
    mutationFn: () => runCustomAgent(agent.id),
    onSuccess: ({ run }) => {
      void queryClient.invalidateQueries({ queryKey: ['custom-agents'] })
      void queryClient.invalidateQueries({ queryKey: ['custom-agent-runs', agent.id] })
      toast(outcomeText(t, run), run.outcome === 'failed' || run.outcome === 'skipped' ? 'error' : 'success')
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  return (
    <Card data-testid="custom-agent-log">
      <CardBody className="space-y-2">
        <p className="truncate text-[0.9375rem] font-semibold" dir="auto" title={agent.name}>{t('agents.custom.log', { name: agent.name })}</p>
        {runs.isError || !runs.data ? (
          <PendingBlock failed={runs.isError} onRetry={() => void runs.refetch()} />
        ) : runs.data.length === 0 ? (
          <p className="py-6 text-center text-[0.9375rem] text-[var(--color-ink-muted)]">{t('agents.custom.logEmpty')}</p>
        ) : (
          <ul className="divide-y divide-[var(--color-border)]">
            {runs.data.map((run, index) => (
              <li key={run.id} className="space-y-1.5 py-2" data-testid="custom-agent-run-row" data-outcome={run.outcome}>
                <div className="flex flex-wrap items-center gap-1.5 text-[0.8125rem]">
                  <Chip tone={run.outcome === 'failed' ? 'bad' : run.outcome === 'skipped' ? 'warn' : run.outcome === 'ok' ? 'ok' : undefined}>{t(`agents.custom.outcome.${run.outcome}`)}</Chip>
                  <Chip>{t(`agents.custom.trigger.${run.trigger}`)}</Chip>
                  {run.engine && <Chip>{t(`agents.custom.engine.${run.engine}`)}</Chip>}
                  <span className="text-[var(--color-ink-subtle)]">{formatDateTime(run.at, i18n.language)}</span>
                </div>
                {run.outcome === 'failed' ? (
                  <FailedState
                    why={run.note}
                    // The newest failed run is the one a retry is about: waiting on the clock, or waiting on a person.
                    retryAt={index === 0 ? agent.retry_at : null}
                    onRetry={canWrite && index === 0 ? () => retry.mutate() : undefined}
                    retrying={retry.isPending}
                  />
                ) : (
                  <p className="text-[0.875rem]" dir="auto">{outcomeText(t, run)}</p>
                )}
                {run.note && run.outcome !== 'failed' && <p className="whitespace-pre-wrap text-[0.875rem] text-[var(--color-ink-muted)] [overflow-wrap:anywhere]" dir="auto">{run.note}</p>}
                <RunProposals run={run} />
              </li>
            ))}
          </ul>
        )}
      </CardBody>
    </Card>
  )
}

/** What happened → what is needed, in the state's own colour: the same card logic as the automation board. */
function FailedState({ why, retryAt, onRetry, retrying }: { why: string | null; retryAt: string | null; onRetry?: () => void; retrying: boolean }) {
  const { t, i18n } = useTranslation()

  return (
    <div className="flex flex-wrap items-stretch gap-1.5" data-testid="custom-agent-failed">
      <div className="min-w-0 flex-1 basis-40 rounded-[var(--radius-control)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] px-2.5 py-1.5">
        <p className="flex items-center gap-1 text-[0.8125rem] font-medium text-[var(--color-danger)]"><CircleAlert className="size-3.5 shrink-0" aria-hidden />{t('agents.custom.failed')}</p>
        {why && <p className="line-clamp-2 text-[0.8125rem] text-[var(--color-ink-muted)] [overflow-wrap:anywhere]" title={why} dir="auto">{why}</p>}
      </div>
      <ArrowRight className="size-4 shrink-0 self-center text-[var(--color-ink-subtle)] rtl:rotate-180" aria-hidden />
      <div className="min-w-0 flex-1 basis-40 rounded-[var(--radius-control)] bg-[color-mix(in_srgb,var(--color-warning)_12%,transparent)] px-2.5 py-1.5">
        {retryAt ? (
          <p className="text-[0.8125rem] font-medium text-[var(--color-warning)]" data-testid="custom-agent-retry-at">{t('agents.custom.retryAt', { when: formatDateTime(retryAt, i18n.language) })}</p>
        ) : (
          <p className="text-[0.8125rem] font-medium text-[var(--color-warning)]">{t('agents.custom.needsYou')}</p>
        )}
        {onRetry && (
          <Button size="sm" variant="outline" className="mt-1" icon={<RotateCw className="size-4" />} loading={retrying} onClick={onRetry} data-testid="custom-agent-retry">{t('agents.custom.retry')}</Button>
        )}
      </div>
    </div>
  )
}

/**
 * What a run filed, decided on the spot. The buttons call the approval inbox's own endpoints, so the server checks
 * the person (and the client's rules) again; a person without that right gets no rows, only the count.
 */
function RunProposals({ run }: { run: CustomAgentRun }) {
  const { t } = useTranslation()

  if (run.proposals === 0) return null

  return (
    <div className="space-y-1" data-testid="custom-agent-run-proposals">
      {run.items.map((p) => <RunProposal key={p.id} initial={p} />)}
      {run.items.length < run.proposals && (
        <p className="flex items-center gap-1 text-[0.8125rem] text-[var(--color-ink-subtle)]" title={t('agents.custom.noRights')} data-testid="custom-agent-no-rights">
          <Info className="size-3.5 shrink-0" aria-hidden />{t('agents.custom.hiddenProposals', { n: run.proposals - run.items.length })}
        </p>
      )}
    </div>
  )
}

function RunProposal({ initial }: { initial: Proposal }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [p, setP] = useState(initial)
  const open = p.status === 'pending' || p.status === 'blocked'
  const decide = useMutation({
    mutationFn: (how: 'approve' | 'reject') => (how === 'approve' ? approveProposal(p.id) : rejectProposal(p.id)),
    onSuccess: ({ proposal }) => {
      setP(proposal)
      void queryClient.invalidateQueries({ queryKey: ['proposals'] })
      toast(t(`proposals.result.${proposal.status}`, { defaultValue: t('proposals.result.default') }), proposal.status === 'failed' || proposal.status === 'blocked' ? 'error' : 'success')
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  return (
    <div className="flex flex-wrap items-center gap-1.5 rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] px-2.5 py-1.5" data-testid="run-proposal" data-status={p.status}>
      <div className="min-w-0 flex-1 basis-40">
        <p className="truncate text-[0.875rem] font-medium" dir="auto" title={p.campaign?.name ?? undefined}>
          {t(`proposals.action.${p.action}`, { defaultValue: p.action })}{p.campaign ? ` · ${p.campaign.name}` : ''}
        </p>
        <p className="line-clamp-2 text-[0.8125rem] text-[var(--color-ink-muted)] [overflow-wrap:anywhere]" dir="auto" title={p.reason}>{p.reason}</p>
      </div>
      {open ? (
        <div className="flex shrink-0 gap-1">
          <Button size="sm" icon={<Check className="size-4" />} loading={decide.isPending && decide.variables === 'approve'} disabled={decide.isPending || p.status === 'blocked'} onClick={() => decide.mutate('approve')} data-testid="run-proposal-approve">{t('proposals.approve')}</Button>
          <Button size="sm" variant="outline" icon={<X className="size-4" />} loading={decide.isPending && decide.variables === 'reject'} disabled={decide.isPending} onClick={() => decide.mutate('reject')} data-testid="run-proposal-reject">{t('proposals.reject')}</Button>
        </div>
      ) : (
        <Chip tone={p.status === 'executed' || p.status === 'approved' ? 'ok' : p.status === 'failed' ? 'bad' : undefined}>{t(`proposals.result.${p.status}`, { defaultValue: t('proposals.result.default') })}</Chip>
      )}
    </div>
  )
}

function AgentForm({ agent, tools, conditions, onClose }: { agent: CustomAgent | null; tools: string[]; conditions: string[]; onClose: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [form, setForm] = useState<CustomAgentInput>(
    agent
      ? { ...BLANK, name: agent.name, role: agent.role, tools: agent.tools, trigger: agent.trigger, mode: agent.mode, ...agent.trigger_config }
      : BLANK,
  )
  const set = <K extends keyof CustomAgentInput>(key: K, value: CustomAgentInput[K]) => setForm((f) => ({ ...f, [key]: value }))
  const toggle = (tool: string) => set('tools', form.tools.includes(tool) ? form.tools.filter((x) => x !== tool) : [...form.tools, tool])
  const needsAnalysis = form.mode === 'auto' && !form.tools.includes('analyze_campaigns')
  const valid = form.name.trim().length >= 2 && form.role.trim().length >= 10 && form.tools.length > 0 && !needsAnalysis

  const save = useMutation({
    mutationFn: () => (agent ? updateCustomAgent(agent.id, form) : createCustomAgent(form)),
    onSuccess: () => { void queryClient.invalidateQueries({ queryKey: ['custom-agents'] }); toast(t('agents.custom.saved'), 'success'); onClose() },
    onError: (e) => toast(translateError(e), 'error'),
  })

  return (
    <Modal
      open
      onClose={onClose}
      title={agent ? t('agents.custom.edit') : t('agents.custom.new')}
      size="lg"
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>{t('common.cancel')}</Button>
          <Button loading={save.isPending} disabled={!valid} onClick={() => save.mutate()} data-testid="custom-agent-save">{t('common.save')}</Button>
        </>
      }
    >
      <div className="space-y-4">
        <Input label={t('agents.custom.name')} value={form.name} maxLength={60} onChange={(e) => set('name', e.target.value)} data-testid="custom-agent-name" dir="auto" />
        <Textarea label={t('agents.custom.role')} hint={t('agents.custom.roleHint')} value={form.role} maxLength={600} rows={3} onChange={(e) => set('role', e.target.value)} data-testid="custom-agent-role" dir="auto" />

        <Field label={t('agents.custom.tools')} hint={t('agents.custom.toolsHint')}>
          <div className="flex flex-wrap gap-1" role="group" aria-label={t('agents.custom.tools')}>
            {tools.map((tool) => (
              <button key={tool} type="button" aria-pressed={form.tools.includes(tool)} onClick={() => toggle(tool)} data-testid={`custom-tool-${tool}`}
                className={cn('pressable rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium', form.tools.includes(tool) ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
                {t(`agentChat.tool.${tool}`)}
              </button>
            ))}
          </div>
        </Field>

        <Field label={t('agents.custom.when')}>
          <OptionChips label={t('agents.custom.when')} value={form.trigger} onChange={(v) => set('trigger', v as CustomTrigger)} testId="custom-trigger"
            options={(['manual', 'schedule', 'condition'] as const).map((k) => ({ key: k, label: t(`agents.custom.trigger.${k}`) }))} />
          {form.trigger === 'schedule' && (
            <div className="mt-2 flex flex-wrap items-center gap-2">
              <OptionChips label={t('agents.custom.cadence')} value={form.cadence ?? 'daily'} onChange={(v) => set('cadence', v as CustomCadence)} testId="custom-cadence"
                options={(['hourly', 'daily', 'weekly'] as const).map((k) => ({ key: k, label: t(`agents.custom.cadences.${k}`) }))} />
              {form.cadence !== 'hourly' && (
                <label className="flex items-center gap-1.5 text-[0.875rem]">
                  {t('agents.custom.hour')}
                  <input type="number" min={0} max={23} value={form.hour ?? 9} onChange={(e) => set('hour', Math.min(23, Math.max(0, Number(e.target.value) || 0)))} className="h-8 w-16 rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] px-2" dir="ltr" data-testid="custom-hour" />
                </label>
              )}
              {form.cadence === 'weekly' && (
                <OptionChips label={t('agents.custom.weekday')} value={String(form.weekday ?? 0)} onChange={(v) => set('weekday', Number(v))} testId="custom-weekday"
                  options={[0, 1, 2, 3, 4, 5, 6].map((d) => ({ key: String(d), label: t(`agents.custom.days.${d}`) }))} />
              )}
            </div>
          )}
          {form.trigger === 'condition' && (
            <OptionChips className="mt-2" label={t('agents.custom.condition')} value={form.condition ?? 'bad_finding'} onChange={(v) => set('condition', v)} testId="custom-condition"
              options={conditions.map((k) => ({ key: k, label: t(`agents.custom.conditions.${k}`) }))} />
          )}
        </Field>

        <Field label={t('agents.custom.modeLabel')} hint={t(`agents.custom.modeHint.${form.mode}`)}>
          <OptionChips label={t('agents.custom.modeLabel')} value={form.mode} onChange={(v) => set('mode', v as CustomMode)} testId="custom-mode"
            options={(['recommend', 'auto'] as const).map((k) => ({ key: k, label: t(`agents.custom.mode.${k}`) }))} />
          {needsAnalysis && <p className="mt-1 text-[0.8125rem] text-[var(--color-danger)]" data-testid="custom-auto-needs">{t('agents.custom.autoNeedsAnalysis')}</p>}
        </Field>
      </div>
    </Modal>
  )
}

function DeleteAgent({ agent, onClose, onDeleted }: { agent: CustomAgent; onClose: () => void; onDeleted: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const remove = useMutation({
    mutationFn: () => deleteCustomAgent(agent.id),
    onSuccess: () => { void queryClient.invalidateQueries({ queryKey: ['custom-agents'] }); onDeleted(); onClose() },
    onError: (e) => toast(translateError(e), 'error'),
  })

  return (
    <Modal open onClose={onClose} title={t('agents.custom.deleteTitle')} size="sm"
      footer={<><Button variant="ghost" onClick={onClose}>{t('common.cancel')}</Button><Button variant="danger" loading={remove.isPending} onClick={() => remove.mutate()} data-testid="custom-agent-delete">{t('common.delete')}</Button></>}>
      <p className="t-body">{t('agents.custom.deleteBody', { name: agent.name })}</p>
    </Modal>
  )
}

function Field({ label, hint, children }: { label: string; hint?: string; children: React.ReactNode }) {
  return (
    <div className="space-y-1">
      <p className="text-[0.875rem] font-medium">{label}</p>
      {children}
      {hint && <p className="text-[0.8125rem] text-[var(--color-ink-subtle)]">{hint}</p>}
    </div>
  )
}

function Chip({ children, tone }: { children: React.ReactNode; tone?: 'ok' | 'warn' | 'bad' }) {
  return (
    <span className={cn('max-w-full truncate rounded-full px-2 py-0.5', tone === 'ok' ? 'bg-[color-mix(in_srgb,var(--color-success)_14%,transparent)] text-[var(--color-success)]' : tone === 'warn' ? 'bg-[color-mix(in_srgb,var(--color-warning)_14%,transparent)] text-[var(--color-warning)]' : tone === 'bad' ? 'bg-[color-mix(in_srgb,var(--color-danger)_14%,transparent)] text-[var(--color-danger)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
      {children}
    </span>
  )
}

type T = ReturnType<typeof useTranslation>['t']

function triggerText(t: T, agent: CustomAgent): string {
  const c = agent.trigger_config
  if (agent.trigger === 'schedule' && c?.cadence) {
    return c.cadence === 'hourly' ? t('agents.custom.cadences.hourly') : c.cadence === 'weekly' ? t('agents.custom.every.weekly', { day: t(`agents.custom.days.${c.weekday ?? 0}`), hour: c.hour ?? 9 }) : t('agents.custom.every.daily', { hour: c.hour ?? 9 })
  }
  if (agent.trigger === 'condition') return t(`agents.custom.conditions.${c?.condition ?? 'bad_finding'}`)

  return t('agents.custom.trigger.manual')
}

/** One line saying what a run did, from its counts and reason — never from server prose. */
function outcomeText(t: T, run: CustomAgentRun): string {
  if (run.outcome === 'skipped') return t(`agents.custom.reason.${run.reason ?? 'paused'}`)
  if (run.outcome === 'failed') return t('agents.custom.failed')
  if (run.outcome === 'duplicate') return t('agents.custom.duplicate')
  if (run.outcome === 'quiet') return t('agents.custom.quiet')

  return t('agents.custom.result', { findings: run.findings, proposals: run.proposals })
}
