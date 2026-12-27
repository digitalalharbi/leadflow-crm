import { useTranslation } from 'react-i18next'
import { Link } from 'react-router-dom'
import { ExternalLink } from 'lucide-react'
import { CompactList, CompactRow } from '@/components/ui'
import { useCampaigns, type CampaignRow } from '@/features/campaigns'
import { useCreatives, type CreativeRow } from '@/features/creatives'
import { formatNumber } from '@/lib/format'
import { useQuery } from '@tanstack/react-query'
import { attributionQuery } from '@/features/integrationCommand'

/** The address of the leads a source counted: every spelling stored for it, so the list holds exactly that number. */
export function sourceLeadsHref(values: string[] | undefined, source: string, days?: number, projectId?: string): string | null {
  const list = values && values.length > 0 ? values : source === 'unknown' ? [] : [source]
  if (list.length === 0) return null

  return `/leads?${list.map((v) => `platform=${encodeURIComponent(v)}`).join('&')}${days ? windowOf(days) : ''}${projectId ? `&project_id=${encodeURIComponent(projectId)}` : ''}`
}

const day = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`

/**
 * The leads behind a campaign's or an ad's number: the same column the number is counted from (the lead's link to the
 * synced row), over the same last-N-days window (N calendar days including today), so the list holds exactly that number.
 */
export function chainLeadsHref(kind: 'campaign' | 'ad', id: string, days: number): string {
  return `/leads?${kind}_ref=${encodeURIComponent(id)}${windowOf(days)}`
}

/** The last N calendar days including today, as the two list filters the number was counted over. */
function windowOf(days: number): string {
  const to = new Date()
  const from = new Date(to.getFullYear(), to.getMonth(), to.getDate() - (days - 1))

  return `&date_from=${day(from)}&date_to=${day(to)}`
}

/**
 * The next step down from one source: its campaigns, and under each campaign its ads, one chain in one list. What the
 * campaign and the ad brought is ours (leads, qualified, won); nothing here is a platform's own claim. A step with no
 * data is absent, never a row of zeros.
 */
export function SourceChain({ family, days, projectId }: { family: string; days: number; projectId?: string }) {
  const { t, i18n } = useTranslation()
  const fmt = (n: number) => formatNumber(n, i18n.language)
  const campaigns = useCampaigns(days, family)
  const ads = useCreatives(days, family)

  const evidence = useSourceEvidence(family, days, projectId)

  if (campaigns.isLoading) return <p className="px-3 py-2 text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid="source-chain-loading">{t('common.loading')}</p>

  const rows: CampaignRow[] = (campaigns.data?.campaigns ?? []).filter((c) => c.leads > 0)
  const adsOf = (id: string): CreativeRow[] => (ads.data?.creatives ?? []).filter((a) => a.campaign?.id === id && a.leads > 0)

  if (rows.length === 0) return <p className="px-3 py-2 text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid="source-chain-empty">{t('marketingSales.chainEmpty')}</p>

  return (
    <>
    {evidence}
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
              action={<OpenLeadsLink href={chainLeadsHref('campaign', c.id, days)} label={t('marketingSales.openLeads')} />}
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
                action={<OpenLeadsLink href={chainLeadsHref('ad', a.id, days)} label={t('marketingSales.openLeads')} />}
              />
            ))}
          </ul>
        </li>
      ))}
    </CompactList>
    </>
  )
}

const EVIDENCE_WINDOWS = [7, 14, 30, 90]

/**
 * How much of what this source brought can be traced, in three separate counts that are never merged: confirmed by an id
 * the platform sent, inferred from a link or a tag, and without any evidence. Taken from the attribution ledger over the
 * same period; absent when the ledger has nothing for the source or the period is not one it keeps.
 */
function useSourceEvidence(family: string, days: number, projectId?: string) {
  const { t, i18n } = useTranslation()
  const supported = EVIDENCE_WINDOWS.includes(days)
  const q = useQuery({ ...attributionQuery(days, projectId ?? null), enabled: supported })
  const row = q.data?.channels.find((c) => c.channel === family)

  if (!supported || !row || row.eligible <= 0) return null

  const fmt = (n: number) => formatNumber(n, i18n.language)

  return (
    <p className="mx-3 mt-2 flex flex-wrap gap-x-3 text-[0.75rem] text-[var(--color-ink-muted)]" data-testid="source-evidence" title={t('marketingSales.evidence.hint', { days })}>
      <span>{t('marketingSales.evidence.title')}</span>
      <span>{t('icmd.attr.verified')} {fmt(row.verified)}</span>
      <span>{t('icmd.attr.inferred')} {fmt(row.inferred)}</span>
      <span>{t('icmd.attr.unknown')} {fmt(row.unattributed)}</span>
      <span>/ {fmt(row.eligible)}</span>
    </p>
  )
}

export function OpenLeadsLink({ href, label }: { href: string; label: string }) {
  return (
    <Link to={href} aria-label={label} title={label} data-testid="source-open-leads" className="grid size-8 place-items-center rounded-full text-[var(--color-ink-muted)] hover:bg-[var(--brand-soft)] hover:text-[var(--brand)]">
      <ExternalLink className="size-4" aria-hidden />
    </Link>
  )
}
