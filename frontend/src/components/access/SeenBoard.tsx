import { EyeOff } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { cn } from '@/lib/cn'

/**
 * "What does this person see": every area of the product as a chip, filled when they may open it
 * and muted when they may not, with the count of what they may do inside it. Elements the
 * workspace hid from them sit under it. It only draws a set it is handed — the server decided it.
 */
export function SeenBoard({ resources, held, hidden = [], testId = 'seen-board' }: {
  resources: string[]
  /** `resource.action` strings the person holds. */
  held: ReadonlySet<string>
  hidden?: string[]
  testId?: string
}) {
  const { t } = useTranslation()
  const seen = resources.filter((r) => held.has(`${r}.view`))
  const unseen = resources.filter((r) => !held.has(`${r}.view`))
  const countOf = (r: string) => [...held].filter((p) => p.startsWith(`${r}.`)).length

  return (
    <div className="space-y-2" data-testid={testId} data-seen={seen.join(',')}>
      <div className="flex flex-wrap items-center gap-1" aria-label={t('permBoard.sees')}>
        <span className="t-caption me-1">{t('permBoard.sees')}</span>
        {seen.length === 0 && <span className="text-[var(--color-ink-subtle)]">—</span>}
        {seen.map((r) => (
          <span key={r} data-testid={`${testId}-see-${r}`} className="inline-flex items-center gap-1 rounded-full bg-[var(--brand-soft)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--brand-text)]">
            {t(`roles.resource.${r}`)}
            <span className="tabular opacity-70">{countOf(r)}</span>
          </span>
        ))}
      </div>
      <div className="flex flex-wrap items-center gap-1" aria-label={t('permBoard.cannot')}>
        <span className="t-caption me-1">{t('permBoard.cannot')}</span>
        {unseen.length === 0 && <span className="text-[var(--color-ink-subtle)]">—</span>}
        {unseen.map((r) => (
          <span key={r} data-testid={`${testId}-no-${r}`} className="rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] text-[var(--color-ink-subtle)]">{t(`roles.resource.${r}`)}</span>
        ))}
      </div>
      {hidden.length > 0 && (
        <div className={cn('flex flex-wrap items-center gap-1')} data-testid={`${testId}-hidden`}>
          <span className="t-caption me-1 inline-flex items-center gap-1"><EyeOff aria-hidden className="size-3.5" />{t('permBoard.hiddenEls')}</span>
          {hidden.map((k) => (
            <span key={k} className="rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] text-[var(--color-ink-muted)]">{t(`access.element.${k}`, { defaultValue: k })}</span>
          ))}
        </div>
      )}
    </div>
  )
}
