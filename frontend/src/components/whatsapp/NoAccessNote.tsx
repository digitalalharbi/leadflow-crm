import { Lock } from 'lucide-react'
import { useTranslation } from 'react-i18next'

/** What a person sees where the server said no: one line that says so, never an empty gap and never a raw error. */
export function NoAccessNote({ what, testId = 'no-access' }: { what: string; testId?: string }) {
  const { t } = useTranslation()
  const text = t('whatsapp.noAccess', { what })
  return (
    <p className="flex min-w-0 items-center gap-2 rounded-[var(--radius-card)] border border-dashed border-[var(--color-line)] px-3 py-2 text-[0.875rem] text-[var(--color-ink-muted)]" title={text} data-testid={testId}>
      <Lock className="size-4 shrink-0" aria-hidden />
      <span className="min-w-0 truncate">{text}</span>
    </p>
  )
}
