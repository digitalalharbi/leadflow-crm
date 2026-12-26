import { Film, Image as ImageIcon, Type } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import type { AdDetailData } from '@/features/adHierarchy'

/**
 * The ad as the platform shows it, in one line-sized block: the thumbnail (or the format's mark), the headline, the text and
 * the call to action. The asset is the platform's own and is shown only as a thumbnail; an ad with no synced creative says so.
 */
export function AdPreview({ detail, onOpen }: { detail: AdDetailData | undefined; onOpen: () => void }) {
  const { t } = useTranslation()
  const p = detail?.preview
  const Icon = p?.format === 'video' ? Film : p?.format === 'image' ? ImageIcon : Type

  return (
    <button type="button" onClick={onOpen} data-testid="ad-preview" className="pressable flex w-full min-w-0 max-w-full items-center gap-3 rounded-[var(--radius-card)] border border-[var(--color-border)] bg-[var(--color-surface-raised)] p-2 text-start">
      <span className="grid size-14 shrink-0 place-items-center overflow-hidden rounded-lg bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]">
        {p?.thumbnail_url ? <img src={p.thumbnail_url} alt="" className="size-full object-cover" loading="lazy" referrerPolicy="no-referrer" /> : <Icon className="size-5" aria-hidden />}
      </span>
      <span className="min-w-0 flex-1">
        <span className="block truncate text-[0.9375rem] font-semibold" title={p?.headline ?? undefined}>{p?.headline ?? '—'}</span>
        <span className="block truncate text-[0.8125rem] text-[var(--color-ink-muted)]" title={p?.body ?? undefined}>{p ? (p.body ?? '—') : t('adAnalysis.absent.needs_connection')}</span>
      </span>
      {p?.call_to_action && <span className="shrink-0 rounded-full bg-[var(--brand-soft)] px-2.5 py-0.5 text-[0.8125rem] font-medium" dir="ltr">{p.call_to_action}</span>}
    </button>
  )
}
