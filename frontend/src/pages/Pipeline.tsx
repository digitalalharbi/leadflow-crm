import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  DndContext, DragOverlay, useDraggable, useDroppable,
  MouseSensor, TouchSensor, useSensor, useSensors,
  type DragEndEvent, type DragStartEvent,
} from '@dnd-kit/core'
import { useTranslation } from 'react-i18next'
import { apiGet } from '@/lib/api'
import { changeLeadStatus, fetchLostReasons } from '@/features/leads'
import { useUi } from '@/stores/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { useApiError } from '@/hooks/useApiError'
import {
  Button, Card, ErrorState, Modal, PageHeader, Skeleton, Tabs, Textarea,
} from '@/components/ui'
import type { LeadListItem, LeadStatus } from '@/types/api'
import { cn } from '@/lib/cn'
import { isExternal } from '@/lib/permissions'
import { TEMPERATURE_COLOR } from '@/components/charts'
import { formatCompact, formatDue, initials } from '@/lib/format'
import { Hourglass, Plus } from 'lucide-react'
import { PipelineHero } from '@/components/pipeline/PipelineHero'
import { usePipelineOverview, type PipelineOverviewData } from '@/components/pipeline/overview'
import { ForecastBoard } from '@/components/pipeline/ForecastBoard'
import { WinLossBoard } from '@/components/pipeline/WinLossBoard'
import { StalledSheet } from '@/components/pipeline/StalledSheet'
import { ValueSheet } from '@/components/pipeline/ValueSheet'
import { usePipelineForecast, usePipelineWinLoss, type ForecastStageData, type PipelineForecastData } from '@/features/pipelineForecast'
import { can, useAuth } from '@/stores/auth'
import { RecommendedActionList } from '@/components/insights/RecommendedActionList'
import { fetchRecommendedActions } from '@/features/recommendedActions'
import { CapacityBoard } from '@/components/sales/CapacityBoard'
import { GoalsCard } from '@/components/sales/GoalsCard'
import { PaceBoard } from '@/components/sales/PaceBoard'
import { PeriodStrip } from '@/components/sales/PeriodStrip'
import { fetchStageDwell, type StageDwellRow } from '@/features/workspace360'
import { CLASSIFICATION_COLOR } from '@/components/visual/classification'

interface Column {
  status: LeadStatus
  position: number
  total: number
  leads: LeadListItem[]
}

/*
 * Every status, including the two the board never shows: the API decides which
 * stages are columns, and a map that only covered today's columns would break
 * silently the day that changes. The compiler enforces completeness here.
 */
const COLUMN_ACCENT: Record<LeadStatus, string> = {
  new: 'bg-[var(--color-status-new)]',
  contacted: 'bg-[var(--color-status-contacted)]',
  replied: 'bg-[var(--color-status-replied)]',
  qualified: 'bg-[var(--color-status-qualified)]',
  appointment: 'bg-[var(--color-status-appointment)]',
  negotiation: 'bg-[var(--color-status-negotiation)]',
  won: 'bg-[var(--color-status-won)]',
  lost: 'bg-[var(--color-status-lost)]',
  invalid: 'bg-[var(--color-status-invalid)]',
  no_response: 'bg-[var(--color-status-no_response)]',
}

type PipelineView = 'board' | 'analysis'

export function PipelinePage() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const [view, setView] = useState<PipelineView>('board')
  // On a phone the board's side panels (targets and capacity, the decisions waiting) are chips on one panel with the stages.
  const [deck, setDeck] = useState<'stages' | 'targets' | 'decisions'>('stages')
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [dragging, setDragging] = useState<LeadListItem | null>(null)
  // On a phone one stage is shown at a time, chosen from the row of stages above it: nothing to swipe to find.
  const [phoneStage, setPhoneStage] = useState<string | null>(null)
  const [lostTarget, setLostTarget] = useState<LeadListItem | null>(null)
  const [lostReasonId, setLostReasonId] = useState('')
  const [lostNote, setLostNote] = useState('')

  // A small activation distance keeps a tap on a card working as a link.
  /*
   * Mouse and touch are separated deliberately.
   *
   * One PointerSensor with a 6px threshold meant that on a phone, any swipe to
   * scroll the board became a drag — the board was unusable with a thumb. A
   * mouse keeps the small distance threshold, and touch requires a short press
   * first, so a swipe scrolls and a hold picks a card up.
   */
  const sensors = useSensors(
    useSensor(MouseSensor, { activationConstraint: { distance: 6 } }),
    useSensor(TouchSensor, { activationConstraint: { delay: 220, tolerance: 8 } }),
  )

  const overview = usePipelineOverview()
  const forecast = usePipelineForecast()
  const winLoss = usePipelineWinLoss()
  const dwell = useQuery({ queryKey: ['pipeline-dwell'], queryFn: fetchStageDwell })
  const user = useAuth((state) => state.user)
  const [stalledStage, setStalledStage] = useState<ForecastStageData | null>(null)
  const [valueLead, setValueLead] = useState<{ id: string; name: string; value: number | null } | null>(null)
  const currency = forecast.data?.currency ?? 'SAR'

  const { data, isLoading, isError, error, refetch } = useQuery({
    queryKey: ['pipeline'],
    queryFn: () => apiGet<{ columns: Column[] }>('/pipeline'),
  })

  const decisionsQ = useQuery({ queryKey: ['recommended-actions'], queryFn: fetchRecommendedActions, enabled: can.has(user, 'analytics.view') && user?.role !== 'sales' && !isExternal(user) })
  const hasDecisions = (decisionsQ.data?.actions ?? []).some((a) => a.status !== 'dismissed')
  const shown = deck === 'decisions' && !hasDecisions ? 'stages' : deck

  const { data: lostReasons = [] } = useQuery({
    queryKey: ['lost-reasons'],
    queryFn: fetchLostReasons,
    enabled: Boolean(lostTarget),
  })

  const moveMutation = useMutation({
    mutationFn: ({ id, status, extra }: { id: string; status: LeadStatus; extra?: Record<string, string> }) =>
      changeLeadStatus(id, status, extra),
    onMutate: async ({ id, status }) => {
      // Optimistic move: the card lands instantly, and is rolled back on failure.
      await queryClient.cancelQueries({ queryKey: ['pipeline'] })
      const previous = queryClient.getQueryData<{ columns: Column[] }>(['pipeline'])

      queryClient.setQueryData<{ columns: Column[] }>(['pipeline'], (current) => {
        if (!current) return current

        let moved: LeadListItem | undefined

        const stripped = current.columns.map((column) => {
          const found = column.leads.find((lead) => lead.id === id)
          if (!found) return column
          moved = found
          return { ...column, leads: column.leads.filter((lead) => lead.id !== id), total: column.total - 1 }
        })

        if (!moved) return current
        const card = { ...moved, status }

        return {
          columns: stripped.map((column) =>
            column.status === status
              ? { ...column, leads: [card, ...column.leads], total: column.total + 1 }
              : column,
          ),
        }
      })

      return { previous }
    },
    onError: (caught, _variables, context) => {
      if (context?.previous) queryClient.setQueryData(['pipeline'], context.previous)
      toast(translateError(caught) || t('pipeline.moveError'), 'error')
    },
    onSettled: () => {
      // The overview shares the ['pipeline'] prefix, so the board and the
      // picture above it are refreshed by one call and cannot disagree.
      void queryClient.invalidateQueries({ queryKey: ['pipeline'] })
      void queryClient.invalidateQueries({ queryKey: ['leads'] })
      void queryClient.invalidateQueries({ queryKey: ['dashboard'] })
      setLostTarget(null)
      setLostReasonId('')
      setLostNote('')
    },
  })

  function handleDragStart(event: DragStartEvent) {
    setDragging((event.active.data.current as { lead: LeadListItem } | undefined)?.lead ?? null)
  }

  function handleDragEnd(event: DragEndEvent) {
    setDragging(null)

    const lead = (event.active.data.current as { lead: LeadListItem } | undefined)?.lead
    const target = event.over?.id as LeadStatus | undefined

    if (!lead || !target || lead.status === target) return

    // Lost needs a reason, so intercept the drop and ask first.
    if (target === 'lost') {
      setLostTarget(lead)
      return
    }

    moveMutation.mutate({ id: lead.id, status: target })
  }

  if (isError) {
    return (
      <>
        <PageHeader title={t('pipeline.title')} />
        <Card><ErrorState message={translateError(error)} onRetry={() => void refetch()} /></Card>
      </>
    )
  }

  return (
    <>
      <PageHeader
        title={t('pipeline.title')}
        inline
        filters={(
          <Tabs<PipelineView>
            testId="pipeline-view"
            value={view}
            onChange={setView}
            items={[{ key: 'board', label: t('pipeline.view.board') }, { key: 'analysis', label: t('pipeline.view.analysis') }]}
          />
        )}
      />

      {/* Two faces, no repeated content: the board is for working, the analysis is for deciding. */}
      {view === 'analysis' && (
        <div className="space-y-3" data-testid="pipeline-analysis">
          <PipelineHero data={overview.data} forecast={forecast.data} />
          <div className="grid gap-3 lg:grid-cols-2">
            <ForecastBoard data={forecast.data} canConfigure={can.manageTenant(user)} onStalled={setStalledStage} />
            <WinLossBoard data={winLoss.data} />
          </div>
        </div>
      )}

      {view === 'board' && (<>
      <OptionChips label={t('pipeline.title')} testId="pipeline-deck" value={shown} onChange={(k) => setDeck(k as typeof deck)} className="lg:hidden"
        options={[{ key: 'stages', label: t('pipeline.deck.stages') }, { key: 'targets', label: t('pipeline.deck.targets') }, ...(can.has(user, 'analytics.view') && hasDecisions ? [{ key: 'decisions', label: t('pipeline.deck.decisions') }] : [])]} />

      <div className={cn('space-y-3', shown !== 'targets' && 'max-lg:hidden')}>
        <GoalsCard />
        <PeriodStrip />
        <PaceBoard />
        <CapacityBoard />
      </div>

      {can.has(user, 'analytics.view') && <div className={cn(shown !== 'decisions' && 'max-lg:hidden')}><RecommendedActionList /></div>}

      {isLoading || !data ? (
        <div className="grid gap-2 lg:[grid-template-columns:repeat(auto-fit,minmax(9.5rem,1fr))]" aria-busy="true">
          {Array.from({ length: 6 }).map((_, i) => (
            <Skeleton key={i} className="h-[28rem] min-w-0" />
          ))}
        </div>
      ) : (
        <DndContext sensors={sensors} onDragStart={handleDragStart} onDragEnd={handleDragEnd}>
          {/*
            On a phone the board is swiped one stage at a time, so it snaps:
            without it a swipe ends wherever the finger left off and the screen
            shows two half-columns, which reads as a broken layout rather than
            as "there is more to the right". Above `lg` the board scrolls
            freely, because there the point is to see several stages at once.
          */}
          {/* A phone picks the stage from a row that wraps, and sees that stage in full; no sideways swiping to find the others. */}
          <div role="tablist" aria-label={t('pipeline.title')} className={cn('flex flex-wrap gap-1.5 pb-3 lg:hidden', shown !== 'stages' && 'max-lg:hidden')} data-testid="pipeline-stage-tabs">
            {data.columns.map((column) => {
              const active = column.status === (phoneStage ?? data.columns[0]?.status)

              return (
                <button
                  key={column.status}
                  type="button"
                  role="tab"
                  aria-selected={active}
                  data-testid={`pipeline-stage-tab-${column.status}`}
                  onClick={() => setPhoneStage(column.status)}
                  className={cn(
                    'pressable inline-flex min-h-11 items-center gap-1.5 rounded-full px-3.5 text-[0.9375rem] font-medium',
                    active ? 'bg-[var(--brand)] text-[var(--brand-ink)] shadow-[var(--shadow-card)]' : 'bg-[var(--color-surface-muted)] text-[var(--color-ink-muted)]',
                  )}
                >
                  {t(`status.${column.status}`)}
                  <span className="tabular-nums text-[0.8125rem]" dir="ltr">{column.total}</span>
                </button>
              )
            })}
          </div>

          {/* Stages share the width; the page never scrolls sideways. A phone shows one stage at a time (the tabs above). */}
          <div className={cn('grid gap-2 pb-2 lg:[grid-template-columns:repeat(auto-fit,minmax(9.5rem,1fr))]', shown !== 'stages' && 'max-lg:hidden')} data-testid="pipeline-board">
            {data.columns.map((column) => (
              <PipelineColumn
                key={column.status}
                column={column}
                overview={overview.data}
                forecast={forecast.data}
                dwell={dwell.data?.find((d) => d.stage === column.status)}
                onStalled={setStalledStage}
                onValue={setValueLead}
                hiddenOnPhone={column.status !== (phoneStage ?? data.columns[0]?.status)}
              />
            ))}
          </div>

          <DragOverlay>{dragging ? <LeadCard lead={dragging} overlay /> : null}</DragOverlay>
        </DndContext>
      )}
      </>)}

      <StalledSheet
        // Read from the live forecast, so a nudge that takes a lead out of "stalled" updates the sheet in place.
        stage={stalledStage ? (forecast.data?.stages.find((x) => x.status === stalledStage.status) ?? stalledStage) : null}
        currency={currency}
        days={forecast.data?.stalled_after_days ?? 3}
        onClose={() => setStalledStage(null)}
      />
      <ValueSheet lead={valueLead} currency={currency} onClose={() => setValueLead(null)} />

      <Modal
        open={Boolean(lostTarget)}
        onClose={() => setLostTarget(null)}
        title={t('status.lost')}
        description={t('leads.lostReasonRequired')}
        size="sm"
        footer={
          <>
            <Button variant="ghost" onClick={() => setLostTarget(null)}>{t('common.cancel')}</Button>
            <Button
              variant="danger"
              disabled={!lostReasonId}
              loading={moveMutation.isPending}
              onClick={() =>
                lostTarget &&
                moveMutation.mutate({
                  id: lostTarget.id,
                  status: 'lost',
                  extra: { lost_reason_id: lostReasonId, ...(lostNote ? { lost_note: lostNote } : {}) },
                })
              }
            >
              {t('common.confirm')}
            </Button>
          </>
        }
      >
        <div className="space-y-4">
          <p className="text-[1rem] font-medium">{lostTarget?.full_name}</p>
          <OptionChips
            label={t('leads.lostReason')}
            testId="lost-reason"
            value={lostReasonId}
            onChange={setLostReasonId}
            options={lostReasons.map((r) => ({ key: String(r.id), label: r.label }))}
          />
          <Textarea
            label={t('leads.lostNote')}
            hint={t('common.optional')}
            value={lostNote}
            onChange={(e) => setLostNote(e.target.value)}
          />
        </div>
      </Modal>
    </>
  )
}

function PipelineColumn({ column, overview, forecast, dwell, onStalled, onValue, hiddenOnPhone }: {
  column: Column
  overview: PipelineOverviewData | undefined
  forecast: PipelineForecastData | undefined
  dwell: StageDwellRow | undefined
  onStalled: (stage: ForecastStageData) => void
  onValue: (lead: { id: string; name: string; value: number | null }) => void
  hiddenOnPhone: boolean
}) {
  const { t, i18n } = useTranslation()
  const stage = overview?.stages.find((s) => s.status === column.status)
  // Open stages are forecast from entered values only; the two ends keep the overview's figures.
  const money = forecast?.stages.find((s) => s.status === column.status)
  const keep = overview?.funnel.find((f) => f.key === column.status)?.keep ?? null
  const { setNodeRef, isOver } = useDroppable({ id: column.status })

  return (
    <section
      ref={setNodeRef}
      data-testid={`pipeline-column-${column.status}`}
      className={cn(
        /*
         * Narrower again with the rail. Six columns at 15.5rem plus a 17rem
         * sidebar still ran past a 1366px screen, and a board you have to
         * scroll sideways is a list with extra steps.
         */
        'flex min-w-0 flex-col rounded-[var(--radius-card)] border',
        'max-lg:w-full',
        hiddenOnPhone && 'max-lg:hidden',
        'bg-[var(--color-surface-muted)] transition-colors',
        isOver
          ? 'border-[var(--brand)] bg-[var(--brand-soft)]'
          : 'border-[var(--color-line)]',
      )}
    >
      {/*
        The stage's colour is a rule along the top edge rather than six tinted
        panels. On a board the cards carry the colour that matters — temperature
        — and a column painted in its own hue competes with every card in it.
      */}
      <header className="relative overflow-hidden rounded-t-[var(--radius-card)] border-b border-[var(--color-line)] px-3 pt-2.5 pb-2">
        <span
          className={cn('absolute inset-x-0 top-0 h-[3px]', COLUMN_ACCENT[column.status])}
          aria-hidden
        />

        <div className="flex items-baseline justify-between gap-2">
          <h2 className="t-small truncate font-semibold" title={t(`status.${column.status}`)}>{t(`status.${column.status}`)}</h2>
          <span data-testid="column-total" className="tabular text-[1.0625rem] font-semibold" dir="ltr">
            {column.total}
          </span>
        </div>

        {/* The stage's own numbers: how many get here, what it is worth, how
            long it has been waiting, how many are hot. Figures, not labels —
            the icon-free layout reads the same in either direction. */}
        {stage && (
          <dl
            className="mt-1 flex items-center gap-2 text-[0.8125rem] tabular-nums text-[var(--color-ink-muted)]"
            dir="ltr"
            data-testid={`stage-stats-${column.status}`}
          >
            {keep !== null && <dd title={t('pipelineBoard.funnel')}>↓ {keep}%</dd>}
            {dwell?.waiting && <dd data-testid={`column-dwell-${column.status}`} title={t('pipelineBoard.dwellWaiting', { count: dwell.waiting.count, days: dwell.waiting.median_days })}>⏱ {dwell.waiting.median_days}</dd>}
            {money
              ? (
                <>
                  <dd data-testid={`column-value-${column.status}`} title={t('pipelineForecast.pipelineValue')}>{money.stage_value === null ? '—' : formatCompact(money.stage_value, i18n.language)}</dd>
                  {money.weighted_value !== null && <dd title={t('pipelineForecast.weighted')} className="text-[var(--brand)]">≈ {formatCompact(money.weighted_value, i18n.language)}</dd>}
                  {money.avg_age_days !== null && <dd title={t('pipelineBoard.age')}>{t('pipelineBoard.days', { count: Math.round(money.avg_age_days) })}</dd>}
                </>
              )
              : (
                <>
                  {stage.value > 0 && <dd>{formatCompact(stage.value, i18n.language)}</dd>}
                  {stage.avg_age_days !== null && <dd title={t('pipelineBoard.age')}>{t('pipelineBoard.days', { count: Math.round(stage.avg_age_days) })}</dd>}
                </>
              )}
            {stage.hot > 0 && (
              <dd className="flex items-center gap-0.5">
                <span className="size-1.5 rounded-full" style={{ background: CLASSIFICATION_COLOR.hot }} aria-hidden />
                {stage.hot}
              </dd>
            )}
          </dl>
        )}
        {money && money.stalled > 0 && (
          <button
            type="button"
            onClick={() => onStalled(money)}
            data-testid={`column-stalled-${column.status}`}
            className="pressable mt-1.5 inline-flex min-h-8 items-center gap-1 rounded-full bg-[var(--color-surface)] px-2.5 text-[0.8125rem] font-semibold text-[var(--color-status-lost)]"
          >
            <Hourglass className="size-3.5" aria-hidden />
            {t('pipelineForecast.stalledCount', { count: money.stalled })}
          </button>
        )}
      </header>

      <div
        data-scroll-area
        className="min-h-24 flex-1 space-y-2 overflow-y-auto p-2"
        style={{ maxHeight: 'max(18rem, calc(100dvh - 14rem))' }}
      >
        {column.leads.length === 0 ? (
          <p className="px-2 py-8 text-center text-[0.875rem] text-[var(--color-ink-subtle)]">
            {t('pipeline.empty')}
          </p>
        ) : (
          column.leads.map((lead) => <DraggableLead key={lead.id} lead={lead} onValue={onValue} />)
        )}

        {column.total > column.leads.length && (
          <p className="px-2 py-2 text-center text-[0.8125rem] text-[var(--color-ink-subtle)]">
            {t('pipeline.showing', { shown: column.leads.length, total: column.total })}
          </p>
        )}
      </div>
    </section>
  )
}

function DraggableLead({ lead, onValue }: { lead: LeadListItem; onValue: (lead: { id: string; name: string; value: number | null }) => void }) {
  const { attributes, listeners, setNodeRef, isDragging } = useDraggable({
    id: lead.id,
    data: { lead },
  })

  return (
    <div ref={setNodeRef} {...listeners} {...attributes} className={cn(isDragging && 'opacity-40')}>
      <LeadCard lead={lead} onValue={onValue} />
    </div>
  )
}

/**
 * A board card carries only what decides the next move.
 *
 * The phone number was on every card and never read — nobody dials from a
 * board, they open the lead. What a rep is scanning for is who is hot, what is
 * late, and whose it is, so those three get the space the phone number had.
 */
function LeadCard({ lead, overlay, onValue }: { lead: LeadListItem; overlay?: boolean; onValue?: (lead: { id: string; name: string; value: number | null }) => void }) {
  const { t, i18n } = useTranslation()

  return (
    <article
      data-testid="pipeline-card"
      className={cn(
        'rounded-[var(--radius-control)] border border-[var(--color-line)] bg-[var(--color-surface)] p-2.5',
        'transition-shadow',
        overlay
          ? 'rotate-1 shadow-[var(--shadow-pop)]'
          : 'shadow-[var(--shadow-card)] hover:shadow-[var(--shadow-raised)]',
      )}
    >
      <div className="flex items-start justify-between gap-2">
        <Link
          to={`/leads/${lead.id}`}
          onPointerDown={(e) => e.stopPropagation()}
          className="min-w-0 flex-1 truncate text-[0.9375rem] font-medium hover:text-[var(--brand)]"
          title={lead.full_name}
        >
          {lead.full_name}
        </Link>

        {/* A dot rather than a badge: at this size the word is noise and the
            colour is the whole message. */}
        <span
          className="mt-1 size-2 shrink-0 rounded-full"
          style={{ background: lead.classification ? CLASSIFICATION_COLOR[lead.classification.key] : TEMPERATURE_COLOR[lead.temperature] }}
          title={lead.classification ? t(`classification.${lead.classification.key}`) : t(`temperature.${lead.temperature}`)}
          aria-label={lead.classification ? t(`classification.${lead.classification.key}`) : t(`temperature.${lead.temperature}`)}
        />
      </div>

      {lead.project?.name && (
        <p className="mt-0.5 truncate text-[0.8125rem] text-[var(--color-ink-subtle)]" title={lead.project.name}>
          {lead.project.name}
        </p>
      )}

      <div className="mt-2 flex items-center justify-between gap-2">
        {lead.next_follow_up_at ? (
          <span
            className={cn(
              'truncate text-[0.8125rem]',
              lead.is_overdue
                ? 'font-medium text-[var(--color-status-lost)]'
                : 'text-[var(--color-ink-muted)]',
            )}
          >
            {formatDue(lead.next_follow_up_at, i18n.language, lead.is_overdue)}
          </span>
        ) : (
          <span className="text-[0.8125rem] text-[var(--color-ink-subtle)]">
            {t('pipeline.noFollowUp')}
          </span>
        )}

        {onValue && !['won', 'lost', 'invalid', 'no_response'].includes(lead.status) && (
          <button
            type="button"
            onPointerDown={(e) => e.stopPropagation()}
            onClick={() => onValue({ id: lead.id, name: lead.full_name, value: lead.expected_value ?? null })}
            data-testid="card-value"
            aria-label={t('pipelineForecast.valueTitle')}
            className="pressable inline-flex min-h-7 shrink-0 items-center gap-0.5 rounded-full bg-[var(--color-chrome-fill)] px-2 text-[0.8125rem] font-semibold tabular-nums text-[var(--color-ink-muted)]"
          >
            {lead.expected_value == null ? <Plus className="size-3" aria-hidden /> : null}
            <span dir="ltr">{lead.expected_value == null ? '—' : formatCompact(lead.expected_value, i18n.language)}</span>
          </button>
        )}

        {lead.assignee && (
          <span
            className="grid size-5 shrink-0 place-items-center rounded-full bg-[var(--color-surface-sunken)] text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]"
            title={lead.assignee.name}
          >
            {initials(lead.assignee.name)}
          </span>
        )}
      </div>
    </article>
  )
}
