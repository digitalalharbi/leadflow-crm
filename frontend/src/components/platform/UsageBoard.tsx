import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Bot, Gauge, SlidersHorizontal, Sparkles, Wallet } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { ActionPill } from './ActionPill'
import { BoardCard, BoardGrid, Button, ErrorState, Input, MetricPill, Sheet, SkeletonCards } from '@/components/ui'
import { Hint, OptionChips, RankedRingBoard, type RankedRow } from '@/components/boards'
import { apiGet, apiPatch } from '@/lib/api'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatNumber } from '@/lib/format'
import type { PlatformPlan } from './types'

type MeterKey = 'seats' | 'projects' | 'leads_per_month' | 'storage_mb'
interface UsageData {
  month: string
  ai: { state: 'open' | 'closed' | 'missing'; monthly_call_cap: number | null; platform_calls: number; plan_quotas: Record<string, number> }
  workspaces: Array<{
    id: string; name: string; plan: string | null
    ai: { used: number; limit: number | null; input_tokens: number; output_tokens: number; reason: string | null }
    meters: Record<MeterKey, { used: number; limit: number | null; alert: boolean; over: boolean }>
  }>
}

const COLORS = ['var(--chart-1)', 'var(--chart-2)', 'var(--chart-3)', 'var(--chart-4)', 'var(--chart-5)', 'var(--chart-6)']
const METERS: MeterKey[] = ['seats', 'projects', 'leads_per_month', 'storage_mb']

/**
 * Consumption and ceilings, on one board: AI use per company as a ring beside its ranking (calls or tokens), the two
 * ceilings that decide whether a call is served (the plan's quota and the platform's monthly cap) and what each plan's
 * quota is, then every company that is over or near a limit as a card that opens it. Editing a quota is a three-step
 * sheet that ends in a confirmation, and the change goes through the audited settings route.
 */
export function UsageBoard() {
  const { t, i18n } = useTranslation()
  const lang = i18n.language
  const navigate = useNavigate()
  const [editing, setEditing] = useState(false)
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['platform-usage'], queryFn: () => apiGet<UsageData>('/super-admin/usage') })

  if (isLoading) return <SkeletonCards count={3} />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  const rows: RankedRow[] = data.workspaces
    .filter((w) => w.ai.used > 0)
    .map((w, index) => ({ key: w.id, label: w.name, color: COLORS[index % COLORS.length], href: `/platform/companies/${w.id}`, values: { calls: w.ai.used, tokens: w.ai.input_tokens + w.ai.output_tokens } }))

  const alerts = data.workspaces.flatMap((w) => [
    ...METERS.filter((m) => w.meters[m].alert).map((m) => ({ id: `${w.id}-${m}`, w, meter: m as MeterKey | 'ai', used: w.meters[m].used, limit: w.meters[m].limit, over: w.meters[m].over })),
    ...(w.ai.limit !== null && w.ai.used >= w.ai.limit * 0.8 ? [{ id: `${w.id}-ai`, w, meter: 'ai' as const, used: w.ai.used, limit: w.ai.limit, over: w.ai.used >= w.ai.limit }] : []),
  ])
  const cap = data.ai.monthly_call_cap
  const totalTokens = data.workspaces.reduce((sum, w) => sum + w.ai.input_tokens + w.ai.output_tokens, 0)

  return (
    <div className="space-y-3" data-testid="usage-board">
      <div className="flex min-w-0 flex-wrap items-center gap-1.5" data-testid="usage-pills">
        <MetricPill label={t('platformAdmin.sections.services')} value={t(`platformAdmin.usage.aiState.${data.ai.state}`)} tone={data.ai.state === 'open' ? 'good' : 'warn'} icon={Bot} testId="usage-ai-state" />
        <span className="inline-flex min-w-0 flex-wrap items-center gap-1 rounded-[var(--radius-card)] bg-[var(--color-chrome-fill)] p-1" data-testid="usage-limit-group" title={t('platformAdmin.usage.limitGroup')}>
          <MetricPill label={t('platformAdmin.usage.calls')} value={formatNumber(data.ai.platform_calls, lang)} icon={Gauge} testId="usage-calls" />
          <MetricPill label={t('platformAdmin.usage.tokens')} value={totalTokens > 0 ? formatNumber(totalTokens, lang) : null} icon={Sparkles} testId="usage-tokens" />
          <ActionPill onPress={() => setEditing(true)} label={t('platformAdmin.usage.cap')} value={cap === null ? t('platformAdmin.usage.capNone') : formatNumber(cap, lang)} tone={cap !== null && data.ai.platform_calls >= cap ? 'bad' : 'neutral'} testId="usage-cap" />
        </span>
        <span className="inline-flex min-w-0 items-center rounded-[var(--radius-card)] bg-[var(--color-chrome-fill)] p-1" data-testid="usage-spend-group" title={t('platformAdmin.usage.spendNote')}>
          <MetricPill label={t('platformAdmin.usage.spendCap')} value={null} icon={Wallet} testId="usage-spend-cap" />
        </span>
        <Hint text={t('platformAdmin.usage.confirmBody')} />
        <Button size="sm" variant="outline" className="ms-auto" icon={<SlidersHorizontal className="size-4" />} onClick={() => setEditing(true)} data-testid="usage-edit">{t('platformAdmin.usage.quotaEdit')}</Button>
      </div>

      <section className="min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]" data-testid="usage-ai-board">
        <RankedRingBoard
          rows={rows}
          metrics={[
            { key: 'calls', label: t('platformAdmin.usage.calls'), format: (v) => formatNumber(v, lang) },
            { key: 'tokens', label: t('platformAdmin.usage.tokens'), format: (v) => formatNumber(v, lang) },
          ]}
          testId="usage-ranked"
        />
      </section>

      {Object.keys(data.ai.plan_quotas).length > 0 && (
        <div className="flex min-w-0 flex-wrap gap-1.5" data-testid="usage-quotas">
          {Object.entries(data.ai.plan_quotas).map(([plan, quota]) => <MetricPill key={plan} label={plan} value={formatNumber(quota, lang)} />)}
        </div>
      )}

      {alerts.length > 0 && (
        <BoardGrid testId="usage-alerts">
          {alerts.map((a) => (
            <BoardCard
              key={a.id}
              testId={`usage-alert-${a.id}`}
              title={a.w.name}
              tone={a.over ? 'bad' : 'warn'}
              figure={`${formatNumber(a.used, lang)}/${a.limit === null ? '∞' : formatNumber(a.limit, lang)}`}
              share={a.limit ? (a.used / a.limit) * 100 : null}
              what={t(a.meter === 'ai' ? 'platformAdmin.usage.calls' : `platformAdmin.usage.meters.${a.meter}`)}
              decision={t(a.over ? 'platformAdmin.usage.over' : 'platformAdmin.usage.near')}
              foot={<button type="button" className="pressable rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.8125rem] font-bold" onClick={() => navigate(`/platform/companies/${a.w.id}`)}>{t('platformAdmin.openCompany')}</button>}
            />
          ))}
        </BoardGrid>
      )}

      <QuotaSheet open={editing} onClose={() => setEditing(false)} quotas={data.ai.plan_quotas} cap={cap} />
    </div>
  )
}

/** Plan -> quota -> confirm. Saves through the audited settings route, which also validates the JSON and the ceiling. */
function QuotaSheet({ open, onClose, quotas, cap }: { open: boolean; onClose: () => void; quotas: Record<string, number>; cap: number | null }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [plan, setPlan] = useState('')
  const [value, setValue] = useState('')
  const [capValue, setCapValue] = useState('')
  const { data } = useQuery({ queryKey: ['platform-plans'], queryFn: () => apiGet<{ plans: PlatformPlan[] }>('/super-admin/plans'), enabled: open })
  const plans = data?.plans.filter((p) => p.is_active) ?? []
  const chosen = plan || plans[0]?.key || ''
  const next = { ...quotas, ...(chosen && value !== '' ? { [chosen]: Math.max(0, Number.parseInt(value, 10) || 0) } : {}) }

  const save = useMutation({
    mutationFn: () => apiPatch('/super-admin/settings', { values: { 'ai.plan_quotas': JSON.stringify(next), ...(capValue !== '' ? { 'ai.monthly_call_cap': Math.max(0, Number.parseInt(capValue, 10) || 0) } : {}) } }),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['platform-usage'] })
      void queryClient.invalidateQueries({ queryKey: ['platform-settings'] })
      toast(t('platformAdmin.usage.saved'), 'success')
      setValue(''); setCapValue('')
      onClose()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <Sheet
      open={open}
      onClose={onClose}
      title={t('platformAdmin.usage.quotaEdit')}
      busy={save.isPending}
      canAdvance={chosen !== ''}
      doneLabel={t('platformAdmin.usage.confirm')}
      onDone={() => save.mutate()}
      testId="quota-sheet"
      steps={[
        {
          key: 'plan', title: t('platformAdmin.usage.pickPlan'),
          body: <OptionChips label={t('platformAdmin.usage.plan')} testId="quota-plan" value={chosen} onChange={(k) => { setPlan(k); setValue(String(quotas[k] ?? '')) }} options={plans.map((p) => ({ key: p.key, label: p.name }))} />,
        },
        {
          key: 'value', title: t('platformAdmin.usage.quota'),
          body: (
            <div className="space-y-2">
              <Input dir="ltr" inputMode="numeric" label={`${t('platformAdmin.usage.quota')} (${t('platformAdmin.usage.perMonth')})`} value={value} onChange={(e) => setValue(e.target.value.replace(/\D/g, ''))} data-testid="quota-value" />
              <Input dir="ltr" inputMode="numeric" label={t('platformAdmin.usage.setCap')} placeholder={cap === null ? '—' : String(cap)} value={capValue} onChange={(e) => setCapValue(e.target.value.replace(/\D/g, ''))} data-testid="quota-cap" />
            </div>
          ),
        },
        {
          key: 'confirm', title: t('platformAdmin.usage.confirm'),
          body: (
            <div className="space-y-2" data-testid="quota-confirm">
              <p className="text-[0.9375rem] font-semibold">{chosen}: {value === '' ? (quotas[chosen] ?? '—') : value}{capValue !== '' && ` · ${t('platformAdmin.usage.cap')}: ${capValue}`}</p>
              <p className="text-[0.8125rem] text-[var(--color-ink-muted)]">{t('platformAdmin.usage.confirmBody')}</p>
            </div>
          ),
        },
      ]}
    />
  )
}
