import { Link } from 'react-router-dom'
import { ArrowLeft, ArrowRight, Lightbulb, Siren, TriangleAlert } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useRecommendations, type Recommendation } from '@/features/recommendations'
import { findingText } from '@/lib/findings'
import { BoardCard, BoardGrid } from '@/components/ui'
import { cn } from '@/lib/cn'

const TONE: Record<Recommendation['severity'], { tone: 'bad' | 'warn' | 'brand'; Icon: typeof Lightbulb }> = {
  critical: { tone: 'bad', Icon: Siren },
  warning: { tone: 'warn', Icon: TriangleAlert },
  info: { tone: 'brand', Icon: Lightbulb },
}

/**
 * From "something moved" to "do this": a few findings that compare campaigns, partners and reps, each
 * with what it means, what to do, and the place to go — a sentence each, never a paragraph. Silent
 * when there is nothing to compare.
 */
export function RecommendationCards({ limit = 4, className }: { limit?: number; className?: string }) {
  const { t, i18n } = useTranslation()
  const { data } = useRecommendations(30)
  const Arrow = i18n.dir() === 'rtl' ? ArrowLeft : ArrowRight
  const items = (data?.items ?? []).slice(0, limit)

  if (items.length === 0) return null

  return (
    <section className={cn('space-y-2', className)} data-testid="recommendations" aria-label={t('recommendations.title')}>
      <h2 className="t-card-title px-1">{t('recommendations.title')}</h2>
      <BoardGrid as="ul" min="20rem" testId="recommendation-list" className="list-none p-0">
        {items.map((item) => {
          const { tone, Icon } = TONE[item.severity]
          const finding = findingText(t, 'finding', item)

          return (
            <BoardCard
              key={item.key}
              as="li"
              testId={`rec-${item.key}`}
              attrs={{ 'data-severity': item.severity }}
              tone={tone}
              icon={Icon}
              title={finding}
              what={<span data-testid="rec-impact">{findingText(t, 'impact', item)}</span>}
              decision={<span data-testid="rec-action">{findingText(t, 'action', item)}</span>}
              foot={item.link ? (
                <Link to={item.link} data-testid="rec-link" className="inline-flex shrink-0 items-center gap-1 text-[var(--brand)] hover:underline">
                  {t('recommendations.open')}<Arrow className="size-4" aria-hidden />
                </Link>
              ) : undefined}
            />
          )
        })}
      </BoardGrid>
    </section>
  )
}
