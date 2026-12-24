import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { FileText, Info, Play } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody, Drawer, Skeleton } from '@/components/ui'
import { RankedRingBoard, TrendsBoard } from '@/components/boards'
import { platformColor } from '@/components/charts'
import { apiGet } from '@/lib/api'
import { runRoutine } from '@/features/agents'
import type { CampaignTotals } from '@/features/campaigns'
import { formatDate, formatMoneyCompact, formatNumber } from '@/lib/format'

interface ReportListItem { id: string; period_from: string; period_to: string; created_at: string | null; totals: CampaignTotals | null }
interface ReportRow { id: string; name: string; platform: string; spend: number | null; leads: number; qualified: number; won: number; cpql: number | null; qualified_rate: number | null }
interface ReportFull {
  id: string
  period_from: string
  period_to: string
  data: {
    totals: CampaignTotals
    previous: CampaignTotals
    by_platform: { platform: string; spend: number | null; leads: number; qualified: number; won: number }[]
    best: ReportRow[]
    worst: ReportRow[]
    notes: string[]
  }
}

/**
 * The reports the Reports Agent wrote, as they were written.
 *
 * A list of weeks; opening one shows the figures against the week before, the
 * platforms side by side, the best and the costliest campaigns, and — always —
 * the notes that say where every number came from.
 */
export function WeeklyReportsTab() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const [open, setOpen] = useState<string | null>(null)

  const list = useQuery({ queryKey: ['agent-reports'], queryFn: () => apiGet<{ reports: ReportListItem[] }>('/agent-reports') })
  const report = useQuery({ queryKey: ['agent-report', open], queryFn: () => apiGet<{ report: ReportFull }>(`/agent-reports/${open}`), enabled: open !== null })

  const generate = useMutation({
    mutationFn: () => runRoutine('weekly_report'),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['agent-reports'] }),
  })

  const money = (v: number | null) => formatMoneyCompact(v, 'SAR', i18n.language)
  const num = (v: number) => formatNumber(v, i18n.language)
  const period = (r: { period_from: string; period_to: string }) => `${formatDate(r.period_from, i18n.language)} – ${formatDate(r.period_to, i18n.language)}`

  return (
    <div className="space-y-3" data-testid="weekly-reports">
      <div className="flex justify-end">
        <Button variant="outline" icon={<Play className="size-4" />} loading={generate.isPending} onClick={() => generate.mutate()} data-testid="generate-report">
          {t('weekly.generate')}
        </Button>
      </div>

      {!list.data ? (
        <Skeleton className="h-40" />
      ) : list.data.reports.length === 0 ? (
        <Card><CardBody><p className="py-8 text-center text-[0.9375rem] text-[var(--color-ink-subtle)]">{t('weekly.none')}</p></CardBody></Card>
      ) : (
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          {list.data.reports.map((r) => (
            <button key={r.id} type="button" onClick={() => setOpen(r.id)} className="text-start" data-testid="weekly-report-card">
              <Card className="h-full transition-shadow hover:shadow-[var(--shadow-raised)]">
                <CardBody className="space-y-3">
                  <p className="flex items-center gap-2 text-[0.9375rem] font-semibold"><FileText className="size-4 text-[var(--brand)]" aria-hidden />{period(r)}</p>
                  {r.totals && (
                    <dl className="grid grid-cols-3 text-center">
                      {[['leads', r.totals.leads], ['qualified', r.totals.qualified], ['won', r.totals.won]].map(([k, v]) => (
                        <div key={k as string}>
                          <dd className="text-[1.125rem] font-bold tabular-nums">{formatNumber(v as number, i18n.language)}</dd>
                          <dt className="text-[0.8125rem] text-[var(--color-ink-subtle)]">{t(`campaigns.figure.${k}`)}</dt>
                        </div>
                      ))}
                    </dl>
                  )}
                </CardBody>
              </Card>
            </button>
          ))}
        </div>
      )}

      <Drawer open={open !== null} onClose={() => setOpen(null)} title={report.data ? period(report.data.report) : t('weekly.title')} size="lg" testId="weekly-report-drawer">
        {report.data && (() => {
          const d = report.data.report.data
          return (
            <div className="space-y-4">
              {/* This week against the one before, with the change pills; cost figures are a dash when nothing was spent. */}
              <TrendsBoard
                testId="weekly-trends"
                currentLabel={period(report.data.report)}
                previousLabel="—"
                rows={[
                  { key: 'leads', label: t('campaigns.figure.leads'), current: d.totals.leads, previous: d.previous.leads, format: num },
                  { key: 'qualified', label: t('campaigns.figure.qualified'), current: d.totals.qualified, previous: d.previous.qualified, format: num },
                  { key: 'won', label: t('campaigns.figure.won'), current: d.totals.won, previous: d.previous.won, format: num },
                  { key: 'spend', label: t('campaigns.figure.spend'), current: d.totals.spend, previous: d.previous.spend, format: money, invert: true },
                  { key: 'cpql', label: t('campaigns.figure.cpql'), current: d.totals.cpql, previous: d.previous.cpql, format: money, invert: true },
                ]}
              />

              <RankedRingBoard
                testId="weekly-platforms"
                rows={d.by_platform.map((p) => ({ key: p.platform, label: t(`platforms.${p.platform}`, { defaultValue: p.platform }), color: platformColor(p.platform), values: { leads: p.leads, qualified: p.qualified, won: p.won, spend: p.spend } }))}
                metrics={[
                  { key: 'leads', label: t('campaigns.figure.leads'), format: num },
                  { key: 'qualified', label: t('campaigns.figure.qualified'), format: num },
                  { key: 'won', label: t('campaigns.figure.won'), format: num },
                  { key: 'spend', label: t('campaigns.figure.spend'), format: money },
                ]}
              />

              {(['best', 'worst'] as const).map((k) => d[k].length > 0 && (
                <RankedRingBoard
                  key={k}
                  testId={`weekly-${k}`}
                  limit={5}
                  rows={d[k].map((c) => ({ key: c.id, label: c.name, color: platformColor(c.platform), values: { qualified: c.qualified, cpql: c.cpql, qualified_rate: c.qualified_rate } }))}
                  metrics={k === 'best'
                    ? [{ key: 'qualified', label: t('campaigns.figure.qualified'), format: num }, { key: 'qualified_rate', label: t('campaignQuality.qualificationRate'), format: (v) => `${v}%`, additive: false }]
                    : [{ key: 'cpql', label: t('campaigns.figure.cpql'), format: money, additive: false }]}
                />
              ))}

              <section className="rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] p-3" data-testid="report-notes">
                <h3 className="mb-1.5 flex items-center gap-1.5 text-[0.875rem] font-semibold"><Info className="size-3.5" aria-hidden />{t('weekly.notes')}</h3>
                <ul className="list-disc space-y-1 ps-4 text-[0.875rem] text-[var(--color-ink-muted)]">
                  {d.notes.map((n) => <li key={n}>{n}</li>)}
                </ul>
              </section>
            </div>
          )
        })()}
      </Drawer>
    </div>
  )
}
