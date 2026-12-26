import { Link } from 'react-router-dom'
import { FileSpreadsheet, FileText, Globe, Hand, Import, MessageCircle, Plug, Share2, HelpCircle } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { platformColor } from '@/components/charts'
import { formatNumber } from '@/lib/format'
import { useSourceLevel, type SourceKind, type SourceLevelRow, type StepAvailability } from '@/features/sourceLevel'

const KIND_ICON: Record<SourceKind, LucideIcon> = {
  ad: Share2, form: Globe, sheet: FileSpreadsheet, webhook: Plug, chat: MessageCircle, import: Import, manual: Hand, other: FileText, unknown: HelpCircle,
}
const STEPS = ['campaign', 'ad_set', 'ad', 'form'] as const
const TONE: Record<Exclude<StepAvailability, null>, string> = { yes: 'var(--color-success)', partial: 'var(--color-warning)', no: 'var(--color-ink-subtle)' }

/**
 * The top of the hierarchy as cards: every source, ad platform or not, with its kind mark. The number on a card is the
 * length of the list it opens. Registrations are a dash when none was recorded. Nothing here adds spend or reach across
 * sources. Not a table: one tap opens the leads.
 */
export function SourceLevelBoard({ range }: { range: { date_from?: string; date_to?: string } }) {
  const { t, i18n } = useTranslation()
  const { data } = useSourceLevel(range)

  if (!data || data.length === 0) return null

  return (
    <section aria-label={t('sourceLevel.title')} data-testid="source-level">
      <ul className="grid grid-cols-[repeat(auto-fit,minmax(11rem,1fr))] gap-2.5">
        {data.map((r) => <SourceCard key={r.id} row={r} lang={i18n.language} />)}
      </ul>
    </section>
  )
}

function SourceCard({ row, lang }: { row: SourceLevelRow; lang: string }) {
  const { t } = useTranslation()
  const Icon = KIND_ICON[row.kind] ?? HelpCircle
  const name = t(`platforms.${row.id}`, { defaultValue: row.id })
  const kind = t(`sourceLevel.kind.${row.kind}`)

  return (
    <li className="min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-2.5 shadow-[var(--shadow-card)]" data-testid="source-card" data-kind={row.kind}>
      <div className="flex min-w-0 items-center gap-2">
        <span aria-hidden className="size-3 shrink-0 rounded-full" style={{ background: platformColor(row.id) }} />
        <span className="min-w-0 flex-1 truncate font-semibold" dir="auto" title={name}>{name}</span>
        <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-[var(--brand-soft)] px-2 py-0.5 text-[0.8125rem]" title={kind} data-testid="source-kind">
          <Icon className="size-3.5" aria-hidden />
          <span className="max-w-[5rem] truncate">{kind}</span>
        </span>
      </div>
      <div className="mt-2 flex items-end justify-between gap-2">
        <Link to={row.href} className="text-2xl font-extrabold tabular-nums hover:underline" dir="ltr" data-testid="source-leads" title={t('sourceLevel.open')}>{formatNumber(row.leads, lang)}</Link>
        <span className="truncate text-[0.8125rem] text-[var(--color-ink-subtle)]" dir="ltr" title={t('sourceLevel.registrations')} data-testid="source-registrations">
          {row.registrations === null ? '—' : formatNumber(row.registrations, lang)}
        </span>
      </div>
      <div className="mt-2 flex flex-wrap gap-1" data-testid="source-steps">
        {STEPS.map((s) => (
          <span key={s} className="inline-flex items-center gap-1 rounded-full border border-[var(--color-line)] px-1.5 py-0.5 text-[0.75rem]"
            title={`${t(`sourceLevel.step.${s}`)}: ${row.levels[s] ? t(`sourceLevel.avail.${row.levels[s]}`) : t('sourceLevel.avail.unknown')}`}>
            <span aria-hidden className="size-2 rounded-full" style={{ background: row.levels[s] ? TONE[row.levels[s] as Exclude<StepAvailability, null>] : 'var(--color-line)' }} />
            <span className="truncate">{t(`sourceLevel.step.${s}`)}</span>
          </span>
        ))}
      </div>
    </li>
  )
}
