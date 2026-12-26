import { Fragment } from 'react'
import { Info } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody } from '@/components/ui'
import { FunnelBoard, Hint, isNum, type FunnelBoardStage } from '@/components/boards'
import type { RealEstateReportData } from '@/features/reportShares'
import type { Ctx } from './ReportSections'

const STEPS = [['leads', 'leads'], ['qualified', 'qualified'], ['appointment', 'visit_booked'], ['visit', 'visit_done'], ['reservation', 'reservation'], ['won', 'sale']] as const
const COST_OF: Record<string, string> = { appointment: 'visit_booked', visit: 'visit_done', reservation: 'reservation', won: 'sale' }

/**
 * The real-estate sales report: source to sale, by project and unit type, how long customers stay in a stage, who is stuck,
 * why they were lost, and the value of reservations kept apart from revenue. An absent figure is a dash with its reason,
 * never a zero; revenue is only what confirmed sales closed for.
 */
export function RealEstateSection({ ctx }: { ctx: Ctx }) {
  const d = ctx.data.real_estate

  if (!d) return null

  return <RealEstateBody d={d} ctx={ctx} />
}

export function RealEstateBody({ d, ctx }: { d: RealEstateReportData; ctx: Pick<Ctx, 'money' | 'num'> }) {
  const { t } = useTranslation()
  const num = (v: number | null | undefined) => (isNum(v) ? ctx.num(v) : '—')
  const stages: FunnelBoardStage[] = STEPS.map(([key, label]) => {
    const cost = d.costs?.[COST_OF[key] ?? '']

    return { key, label: t(`reRep.step.${label}`), count: d.funnel[key], ...(d.previous !== undefined ? { previous: d.previous?.funnel[key] ?? null } : {}), cost: cost ? (cost.value !== null ? ctx.money(cost.value) : '—') : undefined }
  })
  const costReason = d.costs ? Object.values(d.costs).find((c) => c.value === null)?.reason : null

  return (
    <div className="space-y-3" data-testid="real-estate-report">
      <Card><CardBody>
        <h2 className="t-card-title mb-3 flex items-center gap-1">{t('reRep.title')}<Hint text={t('reRep.hint')} /></h2>
        <FunnelBoard stages={stages} testId="real-estate-funnel" />
        {costReason && <p className="t-caption mt-2 flex items-center gap-1" data-testid="re-cost-reason"><Info className="size-3.5" aria-hidden />{t(`reRep.costReason.${costReason}`)}</p>}
      </CardBody></Card>

      {d.confirmed && (d.confirmed.cost || d.confirmed.revenue) && (
        <Card data-testid="re-confirmed"><CardBody>
          <h3 className="t-card-title mb-2">{t('reRep.confirmed.title')}</h3>
          <dl className="grid grid-cols-2 gap-2 text-[0.9375rem]">
            {d.confirmed.cost && <><dt className="text-[var(--color-ink-muted)]">{t('reRep.confirmed.cost')}</dt><dd className="text-end tabular-nums" data-testid="re-confirmed-cost" title={d.confirmed.cost.reason ? t('reRep.confirmed.reason') : undefined}>{isNum(d.confirmed.cost.total) ? ctx.money(d.confirmed.cost.total) : '—'}</dd></>}
            {d.confirmed.cost?.per && Object.entries(d.confirmed.cost.per).map(([key, value]) => (
              <Fragment key={key}><dt className="text-[var(--color-ink-muted)]">{t('reRep.confirmed.costPer', { step: t(`reRep.step.${key}`) })}</dt><dd className="text-end tabular-nums" data-testid={`re-confirmed-per-${key}`}>{isNum(value) ? ctx.money(value) : '—'}</dd></Fragment>
            ))}
            {d.confirmed.revenue && <><dt className="text-[var(--color-ink-muted)]">{t('reRep.confirmed.revenue')}</dt><dd className="text-end tabular-nums" data-testid="re-confirmed-revenue" title={d.confirmed.revenue.reason ? t('reRep.confirmed.reason') : undefined}>{isNum(d.confirmed.revenue.total) ? ctx.money(d.confirmed.revenue.total) : '—'}</dd></>}
          </dl>
        </CardBody></Card>
      )}

      <div className="grid gap-3 md:grid-cols-2">
        <Card data-testid="re-money"><CardBody>
          <h3 className="t-card-title mb-2">{t('reRep.money.title')}</h3>
          <dl className="grid grid-cols-2 gap-2 text-[0.9375rem]">
            <dt className="text-[var(--color-ink-muted)]">{t('reRep.money.open')}</dt><dd className="text-end tabular-nums">{num(d.money.reservations.open)}</dd>
            {d.money.reserved_value !== undefined && <><dt className="text-[var(--color-ink-muted)]">{t('reRep.money.reserved')}</dt><dd className="text-end tabular-nums" data-testid="re-reserved">{isNum(d.money.reserved_value) ? ctx.money(d.money.reserved_value) : '—'}</dd></>}
            <dt className="text-[var(--color-ink-muted)]">{t('reRep.money.sales')}</dt><dd className="text-end tabular-nums">{num(d.money.sales)}</dd>
            {d.money.revenue !== undefined && <><dt className="text-[var(--color-ink-muted)]">{t('reRep.money.revenue')}</dt><dd className="text-end tabular-nums" data-testid="re-revenue">{isNum(d.money.revenue) ? ctx.money(d.money.revenue) : '—'}</dd></>}
            <dt className="text-[var(--color-ink-muted)]">{t('reRep.money.lapsed')}</dt><dd className="text-end tabular-nums">{num(d.money.reservations.lapsed)}</dd>
          </dl>
          {(d.money.unpriced_sales ?? 0) > 0 && <p className="t-caption mt-2 flex items-center gap-1"><Info className="size-3.5" aria-hidden />{t('reRep.money.unpriced', { count: d.money.unpriced_sales })}</p>}
        </CardBody></Card>

        <Card data-testid="re-stages"><CardBody>
          <h3 className="t-card-title mb-2 flex items-center gap-1">{t('reRep.stages.title')}<Hint text={t('reRep.stages.hint', { days: d.stall_days })} /></h3>
          {d.stage_days.length === 0 && d.stalled.length === 0 ? <p className="py-4 text-center text-[var(--color-ink-muted)]">—</p> : (
            <table className="w-full text-[0.9375rem]">
              <thead><tr className="text-[var(--color-ink-muted)]"><th className="text-start font-medium">{t('reRep.stages.stage')}</th><th className="text-end font-medium">{t('reRep.stages.days')}</th><th className="text-end font-medium">{t('reRep.stages.stalled')}</th></tr></thead>
              <tbody>
                {Array.from(new Set([...d.stage_days.map((r) => r.stage), ...d.stalled.map((r) => r.stage)])).map((stage) => (
                  <tr key={stage}>
                    <td>{t(`status.${stage}`, { defaultValue: stage })}</td>
                    <td className="text-end tabular-nums">{d.stage_days.find((r) => r.stage === stage)?.median_days ?? '—'}</td>
                    <td className="text-end tabular-nums">{d.stalled.find((r) => r.stage === stage)?.stalled ?? '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </CardBody></Card>
      </div>

      <Table
        testId="re-projects" title={t('reRep.projects')}
        head={['name', 'leads', 'qualified', 'visits_done', 'reservations', 'sales', ...(d.projects.some((r) => 'revenue' in r) ? ['revenue'] : [])]}
        rows={d.projects.map((r) => ({ key: r.name ?? '—', cells: { name: r.name ?? '—', leads: num(r.leads), qualified: num(r.qualified), visits_done: num(r.visits_done), reservations: num(r.reservations), sales: num(r.sales), revenue: isNum(r.revenue) ? ctx.money(r.revenue) : '—' } }))}
      />
      <Table
        testId="re-unit-types" title={t('reRep.unitTypes')}
        head={['name', 'leads', 'qualified', 'visits_done', 'reservations', 'sales']}
        rows={d.unit_types.map((r) => ({ key: r.unit_type, cells: { name: r.unit_type === 'unspecified' ? t('reRep.unspecified') : r.unit_type, leads: num(r.leads), qualified: num(r.qualified), visits_done: num(r.visits_done), reservations: num(r.reservations), sales: num(r.sales) } }))}
      />
      <Table
        testId="re-losses" title={t('reRep.losses')}
        head={['name', 'count']}
        rows={d.losses.rows.map((r) => ({ key: r.key, cells: { name: r.label ?? t('reRep.noReason'), count: num(r.count) } }))}
      />
    </div>
  )
}

function Table({ testId, title, head, rows }: { testId: string; title: string; head: string[]; rows: { key: string; cells: Record<string, string> }[] }) {
  const { t } = useTranslation()

  if (rows.length === 0) return null

  return (
    <Card data-testid={testId}><CardBody>
      <h3 className="t-card-title mb-2">{title}</h3>
      <table className="w-full table-fixed text-[0.9375rem]">
        <thead><tr className="text-[var(--color-ink-muted)]">{head.map((h, i) => <th key={h} className={`font-medium ${i === 0 ? 'w-2/5 text-start' : 'text-end'}`}>{t(`reRep.col.${h}`)}</th>)}</tr></thead>
        <tbody>
          {rows.map((r) => (
            <tr key={r.key}>{head.map((h, i) => <td key={h} title={r.cells[h]} className={i === 0 ? 'truncate' : 'text-end tabular-nums'}>{r.cells[h]}</td>)}</tr>
          ))}
        </tbody>
      </table>
    </CardBody></Card>
  )
}
