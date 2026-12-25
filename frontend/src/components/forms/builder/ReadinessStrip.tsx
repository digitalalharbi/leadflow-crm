import { Check, Minus, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { StatusMark } from '@/components/ui'
import type { Readiness } from '@/lib/formReadiness'

/** What the page still needs before it goes out: one small mark per requirement, the word on hover, a blocker in red. */
export function ReadinessStrip({ items }: { items: Readiness[] }) {
  const { t } = useTranslation()

  return (
    <ul className="flex flex-wrap items-center gap-1.5" data-testid="readiness-strip" aria-label={t('hub.builder.ready.title')}>
      {items.map((r) => (
        <li key={r.key} className="inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.8125rem]" data-testid={`ready-${r.key}`} data-ok={r.ok}>
          <StatusMark tone={r.ok ? 'good' : r.blocker ? 'bad' : 'warn'} icon={r.ok ? Check : r.blocker ? X : Minus} label={t(`hub.builder.ready.${r.key}.${r.ok ? 'ok' : 'no'}`)} />
          <span className="truncate">{t(`hub.builder.ready.${r.key}.name`)}</span>
        </li>
      ))}
    </ul>
  )
}
