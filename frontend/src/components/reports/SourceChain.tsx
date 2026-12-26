import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { ExternalLink } from 'lucide-react'
import { CompactList, CompactRow } from '@/components/ui'
import { useCampaigns, type CampaignRow } from '@/features/campaigns'
import { useCreatives, type CreativeRow } from '@/features/creatives'
import { formatNumber } from '@/lib/format'

/** The address of the leads a source counted: every spelling stored for it, so the list holds exactly that number. */
export function sourceLeadsHref(values: string[] | undefined, source: string): string | null {
  const list = values && values.length > 0 ? values : source === 'unknown' ? [] : [source]
  if (list.length === 0) return null

  return `/leads?${list.map((v) => `platform=${encodeURIComponent(v)}`).join('&')}`
}

/**
 * The next step down from one source: its campaigns, and under each campaign its ads, one chain in one list. What the
 * campaign and the ad brought is ours (leads, qualified, won); nothing here is a platform's own claim. A step with no
 * data is absent, never a row of zeros.
 */
export function SourceChain({ family, days }: { family: string; days: number }) {
  const { t, i18n } = useTranslation()
  const fmt = (n: number) => formatNumber(n, i18n.language)
  const campaigns = useCampaigns(days, family)
  const ads = useCreatives(days, family)

  if (campaigns.isLoading) return <p className="px-3 py-2 text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid="source-chain-loading">{t('common.loading')}</p>

  const rows: CampaignRow[] = (campaigns.data?.campaigns ?? []).filter((c) => c.leads > 0)
  const adsOf = (id: string): CreativeRow[] => (ads.data?.creatives ?? []).filter((a) => a.campaign?.id === id && a.leads > 0)

  if (rows.length === 0) return <p className="px-3 py-2 text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid="source-chain-empty">{t('marketingSales.chainEmpty')}</p>

  return (
    <CompactList testId="source-chain" label={t('marketingSales.chainTitle')} className="m-2">
      {rows.map((c) => (
        <li key={c.id} className="list-none" data-testid="chain-campaign">
          <ul>
            <CompactRow
              href={`/campaigns/${c.id}`}
              title={c.name}
              subtitle={`${t('manager.reFunnel.qualified')} ${fmt(c.qualified)} / ${fmt(c.leads)} · ${t('campaigns.won')} ${fmt(c.won)}`}
              figure={fmt(c.leads)}
              tone={c.leads >= 10 && c.qualified / c.leads < 0.25 ? 'warn' : 'neutral'}
              mark={t('marketingSales.campaignTitle')}
            />
            {adsOf(c.id).map((a) => (
              <CompactRow
                key={a.id}
                testId="chain-ad"
                className="ps-6"
                href={a.external_id ? `/ads/${encodeURIComponent(family)}/${encodeURIComponent(a.external_id)}` : undefined}
                title={a.name}
                subtitle={`${t('manager.reFunnel.qualified')} ${fmt(a.qualified)} / ${fmt(a.leads)} · ${t('campaigns.won')} ${fmt(a.won)}`}
                figure={fmt(a.leads)}
              />
            ))}
          </ul>
        </li>
      ))}
    </CompactList>
  )
}

export function OpenLeadsLink({ href, label }: { href: string; label: string }) {
  return (
    <Link to={href} aria-label={label} title={label} data-testid="source-open-leads" className="grid size-8 place-items-center rounded-full text-[var(--color-ink-muted)] hover:bg-[var(--brand-soft)] hover:text-[var(--brand)]">
      <ExternalLink className="size-4" aria-hidden />
    </Link>
  )
}
