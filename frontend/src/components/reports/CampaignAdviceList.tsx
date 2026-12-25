import { useTranslation } from 'react-i18next'
import { Button, CompactList, CompactRow } from '@/components/ui'
import { useAdviceStep, useCampaignAdvice, type AdviceRow, type AdviceSide } from '@/features/campaignAdvice'
import { useApiError } from '@/hooks/useApiError'
import { formatNumber } from '@/lib/format'
import { useUi } from '@/stores/ui'

/**
 * Campaigns that buy leads nobody qualifies, as one list where each row answers the five questions: what happened, why,
 * the action, who carries it, and what came of it. Every step only records a decision inside Mohtam: the pause on the ad
 * account is made by a person, after the approval; nothing here spends, sends or changes an ad account by itself.
 */
export function CampaignAdviceList({ range }: { range: { date_from?: string; date_to?: string } }) {
  const { t, i18n } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const { data } = useCampaignAdvice(range)
  const step = useAdviceStep()
  const fmt = (n: number) => formatNumber(n, i18n.language)
  const pct = (v: number | null) => (v === null ? '—' : `${fmt(v)}%`)
  const side = (s: AdviceSide) => `${pct(s.rate)} (${fmt(s.leads)})`

  if (!data || data.length === 0) return null

  const run = (mutation: { mutate: (v: never, o: { onError: (e: unknown) => void }) => void }, value: unknown) => mutation.mutate(value as never, { onError: (e) => toast(translateError(e), 'error') })

  const button = (r: AdviceRow) => {
    const a = r.recommended

    if (r.state === 'done') return null
    if (!a) {
      return (
        <Button size="sm" variant="outline" loading={step.propose.isPending} data-testid="advice-propose"
          onClick={() => run(step.propose, { campaignId: r.campaign.id, metric: r.metric, reason: t('marketingSales.advice.reason', { rate: pct(r.what.rate), base: pct(r.what.base) }) })}>
          {t('marketingSales.advice.propose')}
        </Button>
      )
    }

    return a.status === 'proposed'
      ? <Button size="sm" variant="outline" loading={step.approve.isPending} data-testid="advice-approve" onClick={() => run(step.approve, a.id)}>{t('marketingSales.advice.approve')}</Button>
      : <Button size="sm" variant="outline" loading={step.execute.isPending} data-testid="advice-execute" onClick={() => run(step.execute, a.id)}>{t('marketingSales.advice.executed')}</Button>
  }

  return (
    <CompactList testId="campaign-advice" label={t('marketingSales.advice.title')}>
      {data.map((r) => {
        const a = r.recommended
        const who = a ? [a.proposed_by && `${t('marketingSales.advice.proposedBy')} ${a.proposed_by}`, a.decided_by && `${t('marketingSales.advice.decidedBy')} ${a.decided_by}`].filter(Boolean).join(' · ') : ''
        const what = `${t('manager.reFunnel.qualified')} ${fmt(r.what.qualified)} / ${fmt(r.what.leads)} · ${pct(r.what.rate)} ${t('marketingSales.advice.vs')} ${pct(r.what.base)}`
        const state = t(`marketingSales.advice.state.${a ? a.status : 'advice'}`)
        const effect = r.impact ? `${t('marketingSales.advice.before')} ${side(r.impact.before)} ← ${t('marketingSales.advice.after')} ${side(r.impact.after)}` : null

        return (
          <CompactRow
            key={r.campaign.id}
            testId="advice-row"
            tone={r.state === 'done' ? 'good' : 'warn'}
            mark={state}
            title={r.campaign.name}
            subtitle={[what, who || null, effect].filter(Boolean).join(' · ')}
            figure={pct(r.what.rate)}
            action={button(r)}
          />
        )
      })}
    </CompactList>
  )
}
