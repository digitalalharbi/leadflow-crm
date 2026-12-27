import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { formatCurrency, formatNumber } from '@/lib/format'
import { OptionChips } from '@/components/boards/FilterChips'
import { cn } from '@/lib/cn'
import { useSourcePath, type PathStepKey } from '@/features/sourcePath'

const ORDER: PathStepKey[] = ['leads', 'qualified', 'interested', 'opportunity', 'visit', 'reservation', 'won']

/**
 * One branch of the hierarchy (source, campaign, ad, content...) followed from its leads to its sales in a single strip.
 * Each step is a link whose number is the length of the list it opens; the bar is that step's share of the leads, so a
 * drop reads at a glance. Lost is shown beside the path, not as a step. Revenue is a dash when no won lead carries a value.
 * Phone first: the strip wraps into rows of cards, never a table, never sideways scroll.
 */
export function SourcePath({ branch, range = {} }: { branch: Record<string, string>; range?: { date_from?: string; date_to?: string } }) {
  const { t, i18n } = useTranslation()
  const { data } = useSourcePath(branch, range)
  // On a phone: one line, two views (the steps, or what came of them), instead of every step as a card.
  const [face, setFace] = useState<'steps' | 'result'>('steps')
  if (!data) return null

  const byKey = new Map(data.steps.map((s) => [s.key, s]))
  const total = byKey.get('leads')?.count ?? 0

  return (
    <section aria-label={t('sourcePath.title')} data-testid="source-path" className="min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-2.5 shadow-[var(--shadow-card)]">
      <OptionChips label={t('sourcePath.title')} testId="path-face" value={face} onChange={(k) => setFace(k as typeof face)} className="sm:hidden"
        options={[{ key: 'steps', label: t('sourcePath.face.steps') }, { key: 'result', label: t('sourcePath.face.result') }]} />
      {face === 'steps' && (
        <ol className="mt-1.5 grid grid-cols-7 gap-0.5 sm:hidden" data-testid="path-line">
          {ORDER.map((key) => {
            const step = byKey.get(key)
            if (!step) return null

            return (
              <li key={key} className="min-w-0">
                <Link to={step.href} className="block min-w-0 rounded-md px-0.5 py-1 text-center" title={`${t(`sourcePath.step.${key}`)} ${formatNumber(step.count, i18n.language)}`}>
                  <span className="block truncate text-[0.6875rem] text-[var(--color-ink-subtle)]">{t(`sourcePath.step.${key}`)}</span>
                  <span className="block truncate text-[0.9375rem] font-extrabold tabular-nums" dir="ltr">{formatNumber(step.count, i18n.language)}</span>
                </Link>
              </li>
            )
          })}
        </ol>
      )}
      <ol className="grid grid-cols-[repeat(auto-fit,minmax(6.5rem,1fr))] gap-2 max-sm:hidden">
        {ORDER.map((key) => {
          const step = byKey.get(key)
          if (!step) return null
          const share = total > 0 ? Math.round((step.count / total) * 100) : null
          return (
            <li key={key} className="min-w-0" data-testid="path-step" data-step={key}>
              <Link to={step.href} className="block min-w-0 rounded-lg p-1.5 hover:bg-[var(--brand-soft)]" title={t('sourcePath.open')}>
                <span className="block truncate text-[0.8125rem] text-[var(--color-ink-subtle)]">{t(`sourcePath.step.${key}`)}</span>
                <span className="block text-xl font-extrabold tabular-nums" dir="ltr" data-testid="path-count">{formatNumber(step.count, i18n.language)}</span>
                <span className="mt-1 block h-1.5 overflow-hidden rounded-full bg-[var(--color-line)]" aria-hidden>
                  <span className="block h-full rounded-full bg-[var(--brand)]" style={{ width: `${share ?? 0}%` }} />
                </span>
                <span className="block text-[0.75rem] text-[var(--color-ink-subtle)]" dir="ltr">{share === null ? '—' : `${share}%`}</span>
              </Link>
            </li>
          )
        })}
      </ol>
      <div className={cn('mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-[0.875rem]', face === 'steps' && 'max-sm:hidden')}>
        <Link to={data.lost.href} className="hover:underline" data-testid="path-lost">
          {t('sourcePath.lost')}: <span className="font-semibold tabular-nums" dir="ltr">{formatNumber(data.lost.count, i18n.language)}</span>
        </Link>
        <span data-testid="path-revenue">
          {t('sourcePath.revenue')}: <span className="font-semibold tabular-nums" dir="ltr">{data.revenue === null ? '—' : formatCurrency(data.revenue, 'SAR', i18n.language)}</span>
        </span>
        {data.won_unpriced > 0 && (
          <span className="text-[var(--color-warning)]" data-testid="path-unpriced">{t('sourcePath.unpriced', { count: data.won_unpriced })}</span>
        )}
      </div>
    </section>
  )
}

/** The same strip for one piece of content (a creative): the path of the leads whose ad used it. */
export function ContentAttribution({ contentId, range }: { contentId: string; range?: { date_from?: string; date_to?: string } }) {
  return <SourcePath branch={{ content: contentId }} range={range} />
}
