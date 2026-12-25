import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Hourglass, Settings2, TrendingUp, Wallet } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Button, Card, CardBody, Modal, Skeleton } from '@/components/ui'
import { Hint, OptionChips } from '@/components/boards'
import { FORECAST_STAGES, setStageProbabilities, type ForecastStage, type ForecastStageData, type PipelineForecastData } from '@/features/pipelineForecast'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatCompact, formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

const CHANCES = ['10', '25', '40', '60', '80', '90']

/**
 * The pipeline as revenue, in one board: what is worth how much, how likely each stage is to close,
 * and where leads have gone quiet. A stage nobody put a value on is a dash with an empty bar; a stage
 * with no chance has no weighted figure. Every count opens the list it counts.
 */
export function ForecastBoard({ data, canConfigure, onStalled }: {
  data: PipelineForecastData | undefined
  canConfigure: boolean
  onStalled: (stage: ForecastStageData) => void
}) {
  const { t, i18n } = useTranslation()
  const [editing, setEditing] = useState(false)

  if (!data) return <Skeleton className="h-64" />

  const money = (v: number | null) => (v === null ? '—' : formatCompact(v, i18n.language))
  const max = Math.max(...data.stages.map((s) => s.stage_value ?? 0), 1)

  return (
    <Card data-testid="forecast-board">
      <CardBody>
        <div className="mb-3 flex items-center justify-between gap-2">
          <h2 className="t-card-title inline-flex items-center gap-1.5">
            {t('pipelineForecast.title')}
            <Hint text={t('pipelineForecast.hint', { count: data.min_sample })} />
          </h2>
          {canConfigure && (
            <button type="button" onClick={() => setEditing(true)} aria-label={t('pipelineForecast.chance')} title={t('pipelineForecast.chance')} data-testid="forecast-configure"
              className="pressable grid size-9 place-items-center rounded-full bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]">
              <Settings2 className="size-4" aria-hidden />
            </button>
          )}
        </div>

        <div className="mb-4 grid grid-cols-3 gap-2" data-testid="forecast-totals">
          <Headline icon={Wallet} label={t('pipelineForecast.pipelineValue')} testId="forecast-pipeline-value" value={money(data.totals.pipeline_value)} currency={data.currency} />
          <Headline icon={TrendingUp} label={t('pipelineForecast.weighted')} testId="forecast-weighted-value" value={money(data.totals.weighted_value)} currency={data.currency}
            note={data.totals.weighted_value !== null && !data.totals.weighted_complete ? t('pipelineForecast.partial') : undefined} />
          <Headline icon={Hourglass} label={t('pipelineForecast.stalled')} testId="forecast-stalled" value={formatNumber(data.totals.stalled, i18n.language)} to="/leads?stalled=1" tone="warn" />
        </div>

        <ul className="space-y-1.5">
          {data.stages.map((stage) => (
            <StageRow key={stage.status} stage={stage} max={max} money={money} onStalled={onStalled} />
          ))}
        </ul>
      </CardBody>

      {canConfigure && <ChanceSheet open={editing} data={data} onClose={() => setEditing(false)} />}
    </Card>
  )
}

function Headline({ icon: Icon, label, value, currency, note, to, testId, tone }: {
  icon: typeof Wallet; label: string; value: string; currency?: string; note?: string; to?: string; testId: string; tone?: 'warn'
}) {
  const body = (
    <>
      <span className="flex items-center gap-1 text-[0.8125rem] text-[var(--color-ink-muted)]"><Icon className="size-3.5" aria-hidden /><span className="truncate" title={label}>{label}</span></span>
      <span className={cn('mt-0.5 block text-[1.25rem] font-bold tabular-nums', tone === 'warn' && value !== '0' && 'text-[var(--color-status-lost)]')} dir="ltr" data-testid={testId}>
        {value}
        {currency && value !== '—' && <span className="ms-1 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]">{currency}</span>}
      </span>
      {note && <span className="text-[0.75rem] text-[var(--color-ink-subtle)]">{note}</span>}
    </>
  )
  const cls = 'min-w-0 rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] px-3 py-2'

  return to ? <Link to={to} className={cn(cls, 'pressable block')}>{body}</Link> : <div className={cls}>{body}</div>
}

function StageRow({ stage, max, money, onStalled }: {
  stage: ForecastStageData; max: number; money: (v: number | null) => string; onStalled: (s: ForecastStageData) => void
}) {
  const { t, i18n } = useTranslation()
  const width = stage.stage_value === null ? 0 : Math.max(2, (stage.stage_value / max) * 100)
  const weightedWidth = stage.weighted_value === null || stage.stage_value === null || stage.stage_value === 0 ? 0 : (stage.weighted_value / stage.stage_value) * width

  return (
    <li data-testid={`forecast-row-${stage.status}`} className="grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2 gap-y-1 rounded-lg px-1 py-1">
      <span className="flex min-w-0 items-center gap-1.5">
        <span aria-hidden className="size-2.5 shrink-0 rounded-full" style={{ background: `var(--color-status-${stage.status})` }} />
        <Link to={`/leads?status[]=${stage.status}`} className="inline-flex min-h-8 items-center truncate text-[0.9375rem] font-medium hover:underline" data-testid={`forecast-count-${stage.status}`} title={t(`status.${stage.status}`)}>
          {t(`status.${stage.status}`)} <span className="tabular-nums text-[var(--color-ink-muted)]" dir="ltr">{formatNumber(stage.count, i18n.language)}</span>
        </Link>
        {stage.stalled > 0 && (
          <button type="button" onClick={() => onStalled(stage)} data-testid={`forecast-stalled-${stage.status}`} title={t('pipelineForecast.stalled')}
            className="pressable inline-flex min-h-7 shrink-0 items-center gap-1 rounded-full bg-[var(--color-surface-muted)] px-2 text-[0.8125rem] font-semibold text-[var(--color-status-lost)]">
            <Hourglass className="size-3" aria-hidden /><span dir="ltr">{stage.stalled}</span>
          </button>
        )}
      </span>
      <span className="flex items-center gap-2 text-[0.9375rem] tabular-nums" dir="ltr">
        <ChancePill stage={stage} />
        <span className="min-w-14 text-end font-bold" data-testid={`forecast-value-${stage.status}`}>{money(stage.stage_value)}</span>
        <span className="min-w-12 text-end text-[var(--color-ink-muted)]" data-testid={`forecast-weighted-${stage.status}`} title={t('pipelineForecast.weighted')}>{money(stage.weighted_value)}</span>
      </span>
      <span className="col-span-2 block h-1.5 overflow-hidden rounded-full bg-[var(--color-chrome-fill)]" aria-hidden>
        <span className="relative block h-full rounded-full opacity-35" style={{ width: `${width}%`, background: `var(--color-status-${stage.status})` }}>
          <span className="absolute inset-y-0 start-0 block rounded-full opacity-100" style={{ width: width ? `${(weightedWidth / width) * 100}%` : 0, background: `var(--color-status-${stage.status})`, filter: 'saturate(1.4)' }} />
        </span>
      </span>
    </li>
  )
}

function ChancePill({ stage }: { stage: ForecastStageData }) {
  const { t } = useTranslation()
  const hint = stage.probability === null ? t('pipelineForecast.noChance') : stage.probability_source === 'workspace' ? t('pipelineForecast.chanceWorkspace') : t('pipelineForecast.chanceHistory')

  return (
    <span title={hint} data-testid={`forecast-chance-${stage.status}`}
      className={cn('rounded-full px-1.5 py-0.5 text-[0.75rem] font-semibold', stage.probability_source === 'workspace' ? 'bg-[var(--brand-soft)] text-[var(--brand)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
      {stage.probability === null ? '—' : `${stage.probability}%`}
    </span>
  )
}

/** The workspace's own chance per stage, chosen with chips; "auto" puts a stage back to what its history says. */
function ChanceSheet({ open, data, onClose }: { open: boolean; data: PipelineForecastData; onClose: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [draft, setDraft] = useState<Partial<Record<ForecastStage, string>>>({})

  const current = (stage: ForecastStage) => draft[stage] ?? (data.configured[stage] !== undefined ? String(data.configured[stage]) : '')

  const save = useMutation({
    mutationFn: () => setStageProbabilities(Object.fromEntries(
      FORECAST_STAGES.filter((s) => draft[s] !== undefined).map((s) => [s, draft[s] === '' ? null : Number(draft[s])]),
    )),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['pipeline'] })
      setDraft({})
      toast(t('common.saved'), 'success')
      onClose()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <Modal open={open} onClose={() => { setDraft({}); onClose() }} size="md" title={t('pipelineForecast.chance')}
      footer={<Button disabled={Object.keys(draft).length === 0} loading={save.isPending} onClick={() => save.mutate()} data-testid="chance-save">{t('common.save')}</Button>}>
      <ul className="space-y-3">
        {data.stages.map((stage) => {
          const own = data.configured[stage.status]
          const options = [
            { key: '', label: stage.probability_source === 'history' && stage.probability !== null ? `${t('pipelineForecast.auto')} ${stage.probability}%` : t('pipelineForecast.auto') },
            ...[...new Set([...CHANCES, ...(own !== undefined ? [String(own)] : [])])].toSorted((a, b) => Number(a) - Number(b)).map((c) => ({ key: c, label: `${c}%` })),
          ]

          return (
            <li key={stage.status} className="space-y-1">
              <span className="flex items-center gap-1.5 text-[0.9375rem] font-medium">
                <span aria-hidden className="size-2.5 rounded-full" style={{ background: `var(--color-status-${stage.status})` }} />
                {t(`status.${stage.status}`)}
              </span>
              <OptionChips label={t(`status.${stage.status}`)} testId={`chance-${stage.status}`} value={current(stage.status)} onChange={(key) => setDraft((d) => ({ ...d, [stage.status]: key }))} options={options} />
            </li>
          )
        })}
      </ul>
    </Modal>
  )
}
