import { useQuery } from '@tanstack/react-query'
import { Ban, Clock3, Gauge, Hourglass, MoonStar, ShieldCheck } from 'lucide-react'
import type { ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { fetchChannels } from '@/features/communications'
import { LoadFailedStrip } from '@/components/messaging/LoadFailedStrip'
import { cn } from '@/lib/cn'

/**
 * The rules every customer send meets, as one row of marks with the longer wording on hover: the WhatsApp window, the
 * template outside it, the opt-out, the per-conversation limit and quiet hours. Read from the server, which enforces them.
 */
export function SendRules() {
  const { t } = useTranslation()
  const { data, isError, refetch } = useQuery({ queryKey: ['communication-channels'], queryFn: fetchChannels, staleTime: 60_000 })
  // The rules a send meets are never silently absent: a failed read says so, with a way to try again.
  if (isError) return <LoadFailedStrip testId="rules-failed" onRetry={() => void refetch()} />
  if (!data) return null
  const rules = data.rules

  return (
    <div className="flex min-w-0 flex-[1_1_100%] flex-wrap items-center gap-1.5 rounded-[var(--radius-card)] bg-[var(--color-chrome-fill)] px-3 py-1.5" data-testid="send-rules">
      <ShieldCheck className="size-4 shrink-0 text-[var(--color-ink-subtle)]" aria-label={t('channels.rules')} />
      <Mark icon={<Clock3 className="size-3.5" aria-hidden />} label={t('channels.rule.window', { hours: rules.whatsapp_window_hours })} tip={t('channels.tip.window')} testId="rule-window" />
      {rules.template_only_outside_window && <Mark icon={<Hourglass className="size-3.5" aria-hidden />} label={t('channels.rule.template')} tip={t('channels.tip.template')} testId="rule-template" />}
      <Mark icon={<Ban className="size-3.5" aria-hidden />} label={t('channels.rule.optOut')} tip={t('channels.tip.optOut')} testId="rule-optout" />
      <Mark icon={<Gauge className="size-3.5" aria-hidden />} label={t('channels.rule.rate', { n: rules.per_lead_per_minute })} tip={t('channels.tip.rate')} testId="rule-rate" />
      <Mark
        icon={<MoonStar className="size-3.5" aria-hidden />}
        label={rules.quiet_hours.enabled ? `${rules.quiet_hours.start ?? '—'}–${rules.quiet_hours.end ?? '—'}` : t('channels.rule.quietOff')}
        tip={t('channels.tip.quiet')}
        testId="rule-quiet"
        on={rules.quiet_hours.enabled}
      />
    </div>
  )
}

function Mark({ icon, label, tip, testId, on = true }: { icon: ReactNode; label: string; tip: string; testId: string; on?: boolean }) {
  return (
    <span title={tip} aria-label={label} data-testid={testId} className={cn('inline-flex items-center gap-1 rounded-full bg-[var(--color-surface)] px-2.5 py-0.5 text-[0.8125rem] font-medium', on ? 'text-[var(--color-ink)]' : 'text-[var(--color-ink-subtle)]')}>
      {icon}
      <span className="hidden truncate sm:inline">{label}</span>
    </span>
  )
}
