import { useTranslation } from 'react-i18next'
import { Button, CompactList, CompactRow } from '@/components/ui'
import { RecommendedActionList } from '@/components/insights/RecommendedActionList'
import { useAdviceStep, useCampaignAdvice, type AdviceRow } from '@/features/campaignAdvice'
import { useApiError } from '@/hooks/useApiError'
import { formatNumber } from '@/lib/format'
import { useUi } from '@/stores/ui'

/**
 * Where marketing quality turns into a decision. Above: what is worth proposing (a campaign, a source or an ad that brings
 * leads nobody qualifies, judged on its own level's average), with the one button that proposes it, and what each campaign
 * action did to its own leads once carried out (before and since, from the funnel rule). Below: the shared action list,
 * where every proposal is approved, carried out and measured, so a decision has one home. Nothing here sends, spends or
 * changes an ad account by itself.
 */
export function CampaignAdviceList({ range }: { range: { date_from?: string; date_to?: string } }) {
  const { t, i18n } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const { data } = useCampaignAdvice(range)
  const step = useAdviceStep()
  const fmt = (n: number) => formatNumber(n, i18n.language)
  const pct = (v: number | null) => (v === null ? '—' : `${fmt(v)}%`)
  // Waiting rows live in the shared list; this one keeps what can still be proposed and what has already been measured.
  const rows = (data ?? []).filter((r) => r.state !== 'waiting')

  const propose = (r: AdviceRow) => step.propose.mutate(
    { ref: r.subject.id, action: r.action, metric: r.metric, scope: r.scope!, reason: t('marketingSales.advice.reason', { rate: pct(r.what.rate), base: pct(r.what.base) }) },
    { onError: (e) => toast(translateError(e), 'error') },
  )

  return (
    <div className="space-y-3">
      {rows.length > 0 && (
        <CompactList testId="campaign-advice" label={t('marketingSales.advice.title')}>
          {rows.map((r) => {
            const what = `${t('manager.reFunnel.qualified')} ${fmt(r.what.qualified)} / ${fmt(r.what.leads)} · ${pct(r.what.rate)} ${t('marketingSales.advice.vs')} ${pct(r.what.base)}`
            // What the server measured on this scope's own leads (counts), when the decision was taken and again after it was carried out.
            const effect = r.recommended?.baseline != null ? `${t('marketingSales.advice.before')} ${fmt(r.recommended.baseline)} ← ${t('marketingSales.advice.after')} ${r.recommended.after == null ? '—' : fmt(r.recommended.after)}` : null

            return (
              <CompactRow
                key={`${r.level}-${r.subject.id}`}
                testId="advice-row"
                href={r.href}
                tone={r.state === 'done' ? 'good' : 'warn'}
                mark={t(`marketingSales.advice.level.${r.level}`)}
                title={r.level === 'source' ? t(`platforms.${r.subject.id}`, { defaultValue: r.subject.name }) : r.level === 'budget' && r.to ? `${r.subject.name} ← ${r.to.name}` : r.subject.name}
                subtitle={[what, effect].filter(Boolean).join(' · ')}
                figure={pct(r.what.rate)}
                action={r.state === 'advice' && r.scope ? (
                  <Button size="sm" variant="outline" loading={step.propose.isPending} data-testid="advice-propose" onClick={() => propose(r)}>{t('marketingSales.advice.propose')}</Button>
                ) : undefined}
              />
            )
          })}
        </CompactList>
      )}
      <RecommendedActionList />
    </div>
  )
}
