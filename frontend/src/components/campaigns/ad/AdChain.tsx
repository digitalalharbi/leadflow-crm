import { useTranslation } from 'react-i18next'
import { CompactList, CompactRow } from '@/components/ui'
import { useAdHierarchy, type HierLevel, type HierRow } from '@/features/adHierarchy'
import { formatNumber } from '@/lib/format'

const STEPS: HierLevel[] = ['account', 'campaign', 'ad_set', 'content', 'form']

/** One step of the chain: what the ad's leads carry at that step, or a dash with the reason it is absent. */
function Step({ level, hier }: { level: HierLevel; hier: Record<string, string> }) {
  const { t, i18n } = useTranslation()
  const q = useAdHierarchy(level, hier)
  const fmt = (n: number) => formatNumber(n, i18n.language)
  const rows: HierRow[] = q.data ?? []
  const shown = rows.length > 0 ? rows : [null]

  return (
    <>
      {shown.map((r, i) => {
        const absent = r === null || r.id === null
        const title = absent ? '—' : (r.name ?? r.id ?? '—')

        return (
          <CompactRow
            key={r?.id ?? `none-${i}`}
            testId={`ad-chain-${level}`}
            mark={t(`adAnalysis.level.${level}`)}
            tone={absent ? 'neutral' : 'brand'}
            title={title}
            subtitle={absent ? (q.isLoading ? t('common.loading') : t(`adAnalysis.absent.${r?.state ?? 'missing'}`)) : (r.name && r.id ? r.id : null)}
            figure={r ? fmt(r.leads) : ''}
            href={r ? r.href : undefined}
          />
        )
      })}
    </>
  )
}

/** Account, campaign, ad set, content and form of one ad, by the platform's own ids, as one list. */
export function AdChain({ source, adId }: { source: string; adId: string }) {
  const { t } = useTranslation()
  const hier = { source, ad: adId }

  return (
    <CompactList testId="ad-chain" label={t('adAnalysis.chainTitle')}>
      {STEPS.map((level) => <Step key={level} level={level} hier={hier} />)}
    </CompactList>
  )
}
