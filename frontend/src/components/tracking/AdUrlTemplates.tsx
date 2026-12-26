import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { CircleHelp, Copy } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Skeleton } from '@/components/ui'
import { fetchAdMacros } from '@/features/tracking'
import { useUi } from '@/stores/ui'

/**
 * The link to paste into an ad, per platform: the link's address with that platform's own placeholders, so the ad's campaign, ad set
 * and ad reach the customer. Platforms are chips; a platform with no confirmed placeholder says so instead of offering a guess.
 */
export function AdUrlTemplates({ uuid }: { uuid: string }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const [picked, setPicked] = useState<string | null>(null)
  const { data, isLoading, isError } = useQuery({ queryKey: ['link-macros', uuid], queryFn: () => fetchAdMacros(uuid) })

  if (isLoading) return <Skeleton className="h-10" />
  if (isError || !data) return <p className="t-caption" data-testid="ad-url-error">—</p>

  const current = data.platforms.find((p) => p.platform === (picked ?? data.platforms[0]?.platform))
  const copy = async (text: string) => {
    try { await navigator.clipboard.writeText(text); toast(t('tracking.copied'), 'success') } catch { toast(text, 'info') }
  }

  return (
    <section className="space-y-2" data-testid="ad-url-templates">
      <h3 className="t-caption">{t('tracking.adUrl.title')}</h3>
      <div className="flex flex-wrap gap-1.5">
        {data.platforms.map((p) => (
          <button key={p.platform} type="button" onClick={() => setPicked(p.platform)} data-testid={`ad-url-${p.platform}`} aria-pressed={current?.platform === p.platform}
            className={`pressable rounded-full px-3 py-1 text-sm font-semibold ${current?.platform === p.platform ? 'bg-[var(--color-brand)] text-white' : 'bg-[var(--color-chrome-fill)]'}`}>
            {t(`tracking.platforms.${p.platform === 'google' ? 'google_ads' : p.platform}`)}
          </button>
        ))}
      </div>
      {current && (
        <div className="flex flex-wrap items-center gap-1.5">
          {current.ad_url ? (
            <button type="button" onClick={() => void copy(current.ad_url as string)} data-testid="ad-url-copy" className="pressable inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-3 py-1.5 text-sm font-semibold">
              <Copy className="size-4" aria-hidden />{t('tracking.adUrl.copy')}
            </button>
          ) : (
            <span className="text-sm text-[var(--color-ink-muted)]" data-testid="ad-url-none">{t(current.kind === 'api' ? 'tracking.adUrl.api' : 'tracking.adUrl.none')}</span>
          )}
          {current.unconfirmed.length > 0 && (
            <span tabIndex={0} role="img" aria-label={t('tracking.adUrl.unconfirmed')} title={`${t('tracking.adUrl.unconfirmed')}: ${current.unconfirmed.join('، ')}`} data-testid="ad-url-unconfirmed" className="inline-flex text-[var(--color-warn,#b45309)]">
              <CircleHelp className="size-5" aria-hidden />
            </span>
          )}
        </div>
      )}
    </section>
  )
}
