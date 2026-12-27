import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Bot, CheckCircle2, CircleDashed, MessageSquareText, Timer, XCircle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { BoardCard, BoardGrid, Button, Card, CardBody, Input, PendingBlock } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { fetchProjectScoring, fetchRoutines, toggleRoutine, updateProjectScoring, type RoutineRow } from '@/features/automation'
import { useAgents } from '@/features/agents'
import { projectListQuery } from '@/features/leads'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { formatRelative } from '@/lib/format'
import { cn } from '@/lib/cn'
import { Hint } from '@/components/boards/Hint'

/** A cron line in words, for the few shapes the routines use. */
function cadenceWords(cadence: string, t: (k: string, o?: Record<string, unknown>) => string): string {
  if (!cadence.includes(' ')) return t(`automation.cadence.${cadence}`, { defaultValue: cadence })

  const [minute, hour, , , weekday] = cadence.split(' ')

  if (minute.startsWith('*/')) return t('automation.cadence.everyMinutes', { count: Number(minute.slice(2)) })
  if (hour === '*') return t('automation.cadence.hourly')
  if (hour.startsWith('*/')) return t('automation.cadence.everyHours', { count: Number(hour.slice(2)) })
  if (weekday !== '*') return t('automation.cadence.weekly', { time: `${hour.padStart(2, '0')}:${minute.padStart(2, '0')}` })

  return t('automation.cadence.dailyAt', { time: `${hour.padStart(2, '0')}:${minute.padStart(2, '0')}` })
}

/**
 * What runs on its own, and whether it has. A routine that has never run on
 * this server says so in plain words — a schedule on paper is not a routine.
 */
export function RoutinesPanel() {
  const { t, i18n } = useTranslation()
  const { data, isError, refetch } = useQuery({ queryKey: ['automation-routines'], queryFn: fetchRoutines })
  const queryClient = useQueryClient()
  const toggle = useMutation({
    mutationFn: (row: RoutineRow) => toggleRoutine(row.key, !row.is_active),
    onSettled: () => void queryClient.invalidateQueries({ queryKey: ['automation-routines'] }),
  })

  if (!data) return <PendingBlock className="h-64" failed={isError} onRetry={() => void refetch()} />

  const groups: Array<{ kind: RoutineRow['kind']; rows: RoutineRow[] }> = [
    { kind: 'system', rows: data.routines.filter((r) => r.kind === 'system') },
    { kind: 'agent', rows: data.routines.filter((r) => r.kind === 'agent') },
  ]

  return (
    <div className="space-y-4" data-testid="routines-panel">
      {groups.map(({ kind, rows }) => (
        <section key={kind} className="space-y-2">
          <h2 className="t-card-title">{t(`automation.routines.${kind}`)}</h2>
          <BoardGrid as="ul" fill min="17rem">
            {rows.map((row) => {
              const Icon = row.status === 'ok' ? CheckCircle2 : row.status === 'failed' ? XCircle : CircleDashed
              const name = t(`automation.routine.${row.key}`, { defaultValue: row.key })
              const cadence = `${cadenceWords(row.cadence, t)}${row.agent ? ` · ${t(`agents.name.${row.agent}`, { defaultValue: row.agent })}` : ''}`
              const last = row.last_run_at ? formatRelative(row.last_run_at, i18n.language) : t('automation.routines.notRun')

              return (
                <BoardCard
                  key={row.key}
                  as="li"
                  testId={`routine-${row.key}`}
                  attrs={{ 'data-status': row.status }}
                  tone={row.status === 'ok' ? 'good' : row.status === 'failed' ? 'bad' : 'neutral'}
                  icon={kind === 'agent' ? Bot : Timer}
                  title={name}
                  subtitle={cadence}
                  meta={<span className="inline-flex items-center gap-1"><Icon className="size-3.5" aria-hidden />{last}</span>}
                  foot={kind === 'agent' ? (
                    <input type="checkbox" role="switch" className="size-7 shrink-0" checked={row.is_active ?? false} disabled={toggle.isPending} onChange={() => toggle.mutate(row)} aria-label={name} data-testid={`toggle-routine-${row.key}`} />
                  ) : undefined}
                />
              )
            })}
          </BoardGrid>
        </section>
      ))}
    </div>
  )
}

/**
 * The agents, as the thinking behind the rules rather than chatbots: who they
 * are and what they look after. Asking one a question is a secondary door.
 */
export function AgentsPanel() {
  const { t } = useTranslation()
  const { data, isError, refetch } = useAgents()

  if (!data) return <PendingBlock className="h-48" failed={isError} onRetry={() => void refetch()} />

  return (
    <div className="space-y-3" data-testid="agents-panel">
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        {data.agents.map((agent) => (
          <Card key={agent.key}>
            <CardBody className="flex items-start gap-3">
              <span className="grid size-10 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--brand)_12%,transparent)] text-[var(--brand)]" aria-hidden>
                <Bot className="size-5" />
              </span>
              <div className="min-w-0">
                <p className="text-[1.0625rem] font-semibold">{agent.name}</p>
                <p className="t-caption line-clamp-2">{agent.role}</p>
                <p className={cn('mt-1 text-[0.8125rem] font-medium', agent.is_active ? 'text-[var(--brand)]' : 'text-[var(--color-ink-subtle)]')}>
                  {t(agent.is_active ? 'automation.agents.active' : 'automation.agents.paused')}
                </p>
              </div>
            </CardBody>
          </Card>
        ))}
      </div>
      <Link to="/agents" className="inline-flex items-center gap-1.5 text-[0.9375rem] font-medium text-[var(--brand)] hover:underline" data-testid="ask-agent">
        <MessageSquareText className="size-4" aria-hidden />
        {t('automation.agents.ask')}
      </Link>
    </div>
  )
}

const SCORING_KEYS = [
  'whatsapp_reply', 'email_open', 'email_click', 'brochure_open', 'qualification_completed',
  'appointment_request', 'no_reply_24h', 'priority_from', 'hot_from', 'warm_from',
] as const

/** Below md the ten fields sit in three panels behind chips; all ten stay mounted. */
const SCORING_PARTS = {
  signals: ['whatsapp_reply', 'email_open', 'email_click', 'brochure_open'],
  actions: ['qualification_completed', 'appointment_request', 'no_reply_24h'],
  lines: ['priority_from', 'hot_from', 'warm_from'],
} as const

/**
 * What each signal is worth for one project, and where its lines fall. Empty
 * keeps the workspace's value; each field says what that is.
 */
export function ScoringCard() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const { data: projects = [] } = useQuery({ ...projectListQuery })
  const [projectId, setProjectId] = useState('')
  const [draft, setDraft] = useState<Record<string, string>>({})
  const [part, setPart] = useState<keyof typeof SCORING_PARTS>('signals')
  const current = projectId || projects[0]?.id || ''

  const { data } = useQuery({
    queryKey: ['project-scoring', current],
    queryFn: () => fetchProjectScoring(current),
    enabled: Boolean(current),
  })

  const save = useMutation({
    mutationFn: () => updateProjectScoring(current, Object.fromEntries(Object.entries(draft).map(([k, v]) => [k, v === '' ? null : Number(v)]))),
    onSuccess: () => {
      setDraft({})
      void queryClient.invalidateQueries({ queryKey: ['project-scoring', current] })
      toast(t('common.saved'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (projects.length === 0) return null

  return (
    <Card data-testid="scoring-card">
      <CardBody className="space-y-3">
        <div className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h2 className="t-card-title flex items-center gap-1">{t('automation.scoring.title')}<Hint text={t('automation.scoring.hint')} /></h2>
          </div>
          <OptionChips label={t('leads.project')} testId="scoring-project" value={current} onChange={(key) => { setProjectId(key); setDraft({}) }}
            options={projects.map((project) => ({ key: project.id, label: project.name }))} />
        </div>
        {data && (
          <OptionChips className="md:hidden" label={t('automation.scoring.title')} testId="scoring-part" value={part} onChange={(k) => setPart(k as keyof typeof SCORING_PARTS)}
            options={(Object.keys(SCORING_PARTS) as Array<keyof typeof SCORING_PARTS>).map((k) => ({ key: k, label: t(`automation.scoring.part${k[0].toUpperCase()}${k.slice(1)}`) }))} />
        )}
        {data && (
          <div className="grid grid-cols-2 gap-2 md:grid-cols-5">
            {SCORING_KEYS.map((key) => {
              const item = data.scoring[key]

              return (
                <div key={key} className={cn('min-w-0', !(SCORING_PARTS[part] as readonly string[]).includes(key) && 'max-md:hidden')}>
                <Input
                  type="number"
                  dir="ltr"
                  label={t(`automation.scoring.${key}`)}
                  hint={item?.custom ? t('automation.scoring.custom') : t('automation.scoring.default', { value: item?.default ?? '' })}
                  value={draft[key] ?? String(item?.value ?? '')}
                  onChange={(e) => setDraft((prev) => ({ ...prev, [key]: e.target.value }))}
                  data-testid={`scoring-${key}`}
                />
                </div>
              )
            })}
          </div>
        )}
        <div className="flex justify-end">
          <Button size="sm" disabled={Object.keys(draft).length === 0} loading={save.isPending} onClick={() => save.mutate()} data-testid="save-scoring">
            {t('common.save')}
          </Button>
        </div>
      </CardBody>
    </Card>
  )
}
