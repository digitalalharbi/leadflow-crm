import { useQuery } from '@tanstack/react-query'
import { Link2, PlugZap } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Skeleton } from '@/components/ui'
import { platformColor } from '@/components/charts'
import { fetchOrigins, type Capability, type OriginClass, type OriginPlatform } from '@/features/tracking'
import { channelOf, gaps, segments } from '@/lib/trackingOrigins'
import type { Channel } from '@/features/tracking'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'

const CLASS_COLOR: Record<OriginClass, string> = {
  tracked: 'var(--brand)', campaign: 'var(--color-info)', organic: 'var(--color-success)', untraceable: 'var(--color-ink-subtle)', paid_missing: 'var(--color-danger)',
}
const CAP_TONE: Record<Capability, string> = { yes: 'var(--color-success)', partial: 'var(--color-warning)', no: 'var(--color-ink-subtle)' }
const COLOR_KEY: Record<string, string> = { meta: 'meta', tiktok: 'tiktok', snapchat: 'snapchat', google_ads: 'google_ads', x: 'x', linkedin: 'linkedin', landing_page: 'website' }

/**
 * Where the period's leads came from, in five honest classes — and the one platform-by-platform thing that is actually wrong.
 * Organic and untraceable leads are shown, never blamed; only a paid lead with no campaign is a gap, and it has one button.
 */
export function OriginsPanel({ days, canEdit, onCreateLink, onReconnect }: { days: number; canEdit: boolean; onCreateLink: (channel: Channel | null) => void; onReconnect: () => void }) {
  const { t, i18n } = useTranslation()
  const { data, isLoading } = useQuery({ queryKey: ['tracking-origins', days], queryFn: () => fetchOrigins(days), placeholderData: (p) => p })

  if (isLoading && !data) return <Skeleton className="h-28" />
  if (!data) return null

  const bar = segments(data.classes)
  const problems = gaps(data.platforms)
  const name = (p: string) => t(`tracking.platforms.${p}`, { defaultValue: t(`tracking.origins.sources.${p}`, { defaultValue: p }) })

  return (
    <div className="space-y-3" data-testid="origins-panel">
      <section className="space-y-2 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]" data-testid="origins-board">
        <div className="flex items-center justify-between gap-2">
          <h3 className="t-card-title truncate" title={t('tracking.origins.title')}>{t('tracking.origins.title')}</h3>
          {data.paid.percent !== null && (
            <span className="shrink-0 rounded-full px-2.5 py-0.5 text-[0.875rem] font-bold" data-testid="origins-paid-gap"
              style={{ background: `color-mix(in srgb, ${data.paid.missing > 0 ? CLASS_COLOR.paid_missing : 'var(--color-success)'} 14%, transparent)`, color: data.paid.missing > 0 ? CLASS_COLOR.paid_missing : 'var(--color-success)' }}>
              {t('tracking.origins.paidGap')}: {data.paid.missing > 0 ? `${formatNumber(data.paid.missing, i18n.language)} · ${data.paid.percent}%` : t('tracking.origins.ok')}
            </span>
          )}
        </div>

        {bar.length === 0 ? <p className="text-[0.9375rem] text-[var(--color-ink-subtle)]" data-testid="origins-empty">{t('tracking.origins.noData')}</p> : (
          <>
            <div className="flex h-3 overflow-hidden rounded-full bg-[var(--color-surface-muted)]" role="img" aria-label={t('tracking.origins.title')} data-testid="origins-bar">
              {bar.map((s) => <span key={s.key} data-testid={`origins-seg-${s.key}`} style={{ width: `${s.width}%`, background: CLASS_COLOR[s.key] }} />)}
            </div>
            <ul className="flex flex-wrap gap-x-4 gap-y-1 text-[0.875rem]" data-testid="origins-legend">
              {bar.map((s) => (
                <li key={s.key} className="flex min-w-0 items-center gap-1.5" data-testid={`origins-class-${s.key}`}>
                  <span className="size-2.5 shrink-0 rounded-full" style={{ background: CLASS_COLOR[s.key] }} aria-hidden />
                  <span className="truncate text-[var(--color-ink-muted)]">{t(`tracking.origins.cls.${s.key}`)}</span>
                  <span className="font-extrabold tabular-nums">{formatNumber(s.count, i18n.language)}</span>
                </li>
              ))}
            </ul>
          </>
        )}

        {problems.length > 0 && (
          <ul className="grid gap-2 sm:grid-cols-2" data-testid="origins-gaps">
            {problems.map((p) => <GapRow key={p.platform} p={p} name={name(p.platform)} canEdit={canEdit} lang={i18n.language} onCreateLink={onCreateLink} onReconnect={onReconnect} />)}
          </ul>
        )}
      </section>

      <Capabilities caps={data.capabilities} fields={data.fields} />
    </div>
  )
}

function GapRow({ p, name, canEdit, lang, onCreateLink, onReconnect }: { p: OriginPlatform; name: string; canEdit: boolean; lang: string; onCreateLink: (channel: Channel | null) => void; onReconnect: () => void }) {
  const { t } = useTranslation()
  const link = p.action === 'create_link'

  return (
    <li className="flex items-center gap-3 rounded-xl border-s-4 border-s-[var(--color-danger)] bg-[var(--color-surface-muted)] p-2.5" data-testid={`origins-gap-${p.platform}`} data-action={p.action ?? ''}>
      <span className="size-3 shrink-0 rounded-full" style={{ background: platformColor(COLOR_KEY[p.platform] ?? null) }} aria-hidden />
      <span className="min-w-0 flex-1 truncate font-semibold">{name}</span>
      <span className="shrink-0 font-extrabold tabular-nums text-[var(--color-danger)]" dir="ltr">{formatNumber(p.missing, lang)}</span>
      {canEdit && (
        <button type="button" onClick={() => (link ? onCreateLink(channelOf(p.platform)) : onReconnect())} data-testid={`origins-action-${p.platform}`}
          className="pressable inline-flex shrink-0 items-center gap-1.5 rounded-full bg-[var(--brand)] px-3 py-1.5 text-[0.875rem] font-bold text-white">
          {link ? <Link2 className="size-4" aria-hidden /> : <PlugZap className="size-4" aria-hidden />}
          {link ? t('tracking.origins.makeLink') : t('tracking.origins.reconnect')}
        </button>
      )}
    </li>
  )
}

/** What each source can supply, as chips: a green chip is sent, an amber one depends on setup, a grey one is never sent. */
function Capabilities({ caps, fields }: { caps: Record<string, Record<string, Capability>>; fields: string[] }) {
  const { t } = useTranslation()

  return (
    <section className="space-y-2 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]" data-testid="capabilities-panel">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="t-card-title">{t('tracking.origins.capsTitle')}</h3>
        <ul className="flex flex-wrap gap-2 text-[0.8125rem] text-[var(--color-ink-muted)]">
          {(['yes', 'partial', 'no'] as const).map((c) => <li key={c} className="flex items-center gap-1"><span className="size-2.5 rounded-full" style={{ background: CAP_TONE[c] }} aria-hidden />{t(`tracking.origins.cap.${c}`)}</li>)}
        </ul>
      </div>
      <ul className="grid gap-2 md:grid-cols-2" data-testid="capabilities-list">
        {Object.entries(caps).map(([source, row]) => (
          <li key={source} className="flex min-w-0 items-start gap-2" data-testid={`caps-${source}`}>
            <span className="w-24 shrink-0 truncate pt-0.5 text-[0.9375rem] font-bold">{t(`tracking.origins.sources.${source}`, { defaultValue: source })}</span>
            <ul className="flex min-w-0 flex-1 flex-wrap gap-1">
              {fields.map((f) => {
                const cap = row[f] ?? 'no'

                return (
                  <li key={f} data-cap={cap} title={`${t(`tracking.origins.field.${f}`)}: ${t(`tracking.origins.cap.${cap}`)}`}
                    className={cn('rounded-full px-2 py-0.5 text-[0.75rem] font-semibold', cap === 'no' && 'line-through opacity-60')}
                    style={{ background: `color-mix(in srgb, ${CAP_TONE[cap]} 16%, transparent)`, color: CAP_TONE[cap] }}>
                    {t(`tracking.origins.field.${f}`)}
                  </li>
                )
              })}
            </ul>
          </li>
        ))}
      </ul>
    </section>
  )
}
