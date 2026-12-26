import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { StatusMark } from '@/components/ui'
import type { Tone } from '@/components/visual/tones'
import { NON_AD_SOURCES, useNonAdSources } from '@/features/nonAdSources'
import { formatNumber } from '@/lib/format'

const TONE = { ok: 'good', quiet: 'warn', failing: 'bad', never: 'neutral' } as const satisfies Record<string, Tone>

/**
 * The four sources that need no platform keys, one chip each straight to its own page: a state mark, the name and the number of new
 * people in the period. Nothing here is read until the server answers, and a source that has never received shows no number at all.
 */
export function NonAdSourceChips() {
  const { t, i18n } = useTranslation()
  const sources = useNonAdSources()

  return (
    <div className="flex min-w-0 flex-wrap gap-1.5" role="group" aria-label={t('nsrc.open')} data-testid="non-ad-source-chips">
      {NON_AD_SOURCES.map((key) => {
        const source = sources.data?.find((s) => s.key === key)

        return (
          <Link key={key} to={`/integrations/sources/${key}`} data-testid={`source-chip-${key}`} className="pressable inline-flex min-h-9 min-w-0 max-w-full items-center gap-1.5 rounded-full border border-[var(--color-line)] bg-[var(--color-surface-raised)] px-3 py-1 text-[0.875rem]">
            <StatusMark tone={source ? TONE[source.state] : 'neutral'} label={source ? t(`nsrc.state.${source.state}`) : '…'} />
            <span className="truncate">{t(`nsrc.name.${key}`)}</span>
            {source && source.received > 0 && <span className="shrink-0 tabular-nums text-[var(--color-ink-muted)]" dir="ltr">{formatNumber(source.received, i18n.language)}</span>}
          </Link>
        )
      })}
    </div>
  )
}
