import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Ban, Clock3, Gauge, Hourglass, Mail, MessageCircle, MoonStar, ShieldCheck } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { fetchChannels, type Capability, type ChannelState } from '@/features/communications'
import { cn } from '@/lib/cn'

const TONE: Record<ChannelState, string> = {
  configured: 'bg-[color-mix(in_srgb,var(--color-success)_14%,transparent)] text-[var(--color-success)]',
  sandbox: 'bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] text-[var(--color-warning)]',
  awaiting_credentials: 'bg-[color-mix(in_srgb,var(--color-warning)_16%,transparent)] text-[var(--color-warning)]',
  not_connected: 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
}

const CAPABILITIES = ['text', 'template', 'document', 'inbound_webhook', 'delivery_receipts', 'referral_attribution'] as const

const dot = (value: Capability | undefined) =>
  value === 'yes' ? 'bg-[var(--color-success)]' : value === 'conditional' ? 'bg-[var(--color-warning)]' : 'bg-[var(--color-line)]'

/**
 * Where each customer channel stands, in one strip: its state in a word and a colour, the provider, what the provider
 * can really do (a dot per capability, with its name on hover), and the rules every send meets. A channel waiting for
 * credentials says so; the strip never shows a sandbox or a half-filled connection as working.
 */
export function ChannelStatusStrip() {
  const { t } = useTranslation()
  const { data, isError, refetch } = useQuery({ queryKey: ['communication-channels'], queryFn: fetchChannels, staleTime: 60_000 })

  if (isError) {
    return <button type="button" onClick={() => void refetch()} className="t-small mb-3 text-[var(--color-ink-muted)] underline" data-testid="channels-retry">{t('channels.failed')}</button>
  }
  if (!data?.whatsapp) return <div className="mb-3 h-12 animate-pulse rounded-2xl bg-[var(--color-chrome-fill)]" aria-hidden />

  const wa = data.whatsapp
  const rules = data.rules

  return (
    <div className="mb-4 grid gap-2 sm:grid-cols-2 xl:grid-cols-4" data-testid="channel-status">
      <article className="flex min-w-0 flex-col gap-2 rounded-2xl border border-[var(--color-line)] p-3" data-testid="channel-whatsapp" data-state={wa.state}>
        <header className="flex min-w-0 items-center gap-2">
          <MessageCircle className="size-4 shrink-0" aria-hidden />
          <span className="min-w-0 flex-1 truncate font-semibold" title={wa.label}>{wa.label}</span>
          <span className={cn('rounded-full px-2 py-0.5 text-[0.75rem] font-semibold', TONE[wa.state])} data-testid="channel-whatsapp-state">{t(`channels.state.${wa.state}`)}</span>
        </header>
        <ul className="flex flex-wrap gap-1.5" aria-label={t('channels.can')}>
          {CAPABILITIES.map((key) => (
            <li key={key} title={`${t(`channels.cap.${key}`)} — ${t(`channels.value.${wa.capabilities[key] ?? 'no'}`)}`} data-testid={`cap-${key}`} data-value={wa.capabilities[key] ?? 'no'} className="inline-flex items-center gap-1 text-[0.75rem] text-[var(--color-ink-muted)]">
              <span className={cn('size-2 rounded-full', dot(wa.capabilities[key]))} aria-hidden />
              <span className="truncate">{t(`channels.cap.${key}`)}</span>
            </li>
          ))}
        </ul>
      </article>

      <article className="flex min-w-0 flex-col gap-2 rounded-2xl border border-[var(--color-line)] p-3" data-testid="channel-email" data-state={data.email.state}>
        <header className="flex min-w-0 items-center gap-2">
          <Mail className="size-4 shrink-0" aria-hidden />
          <span className="min-w-0 flex-1 truncate font-semibold">{t('inbox.channel_email')}</span>
          <span className={cn('rounded-full px-2 py-0.5 text-[0.75rem] font-semibold', TONE[data.email.state])} data-testid="channel-email-state">{t(`channels.state.${data.email.state}`)}</span>
        </header>
        <p className="flex items-center gap-1.5 text-[0.75rem] text-[var(--color-ink-muted)]" title={t('channels.cap.replies')}>
          <span className={cn('size-2 rounded-full', data.email.replies_tracked ? 'bg-[var(--color-success)]' : 'bg-[var(--color-line)]')} aria-hidden />
          {t('channels.cap.replies')}
        </p>
      </article>

      <article className="flex min-w-0 flex-col gap-2 rounded-2xl border border-[var(--color-line)] p-3 sm:col-span-2" data-testid="channel-rules">
        <header className="flex items-center gap-2"><ShieldCheck className="size-4 shrink-0" aria-hidden /><span className="font-semibold">{t('channels.rules')}</span></header>
        <ul className="flex flex-wrap gap-1.5">
          <Chip icon={<Clock3 className="size-3.5" aria-hidden />} label={t('channels.rule.window', { hours: rules.whatsapp_window_hours })} tip={t('channels.tip.window')} testId="rule-window" />
          {rules.template_only_outside_window && <Chip icon={<Hourglass className="size-3.5" aria-hidden />} label={t('channels.rule.template')} tip={t('channels.tip.template')} testId="rule-template" />}
          <Chip icon={<Ban className="size-3.5" aria-hidden />} label={t('channels.rule.optOut')} tip={t('channels.tip.optOut')} testId="rule-optout" />
          <Chip icon={<Gauge className="size-3.5" aria-hidden />} label={t('channels.rule.rate', { n: rules.per_lead_per_minute })} tip={t('channels.tip.rate')} testId="rule-rate" />
          <Chip
            icon={<MoonStar className="size-3.5" aria-hidden />}
            label={rules.quiet_hours.enabled ? `${rules.quiet_hours.start ?? '—'}–${rules.quiet_hours.end ?? '—'}` : t('channels.rule.quietOff')}
            tip={t('channels.tip.quiet')}
            testId="rule-quiet"
            on={rules.quiet_hours.enabled}
          />
          {data.approvals.waiting > 0 && (
            <li>
              <Link to="/automation?tab=history" data-testid="approvals-waiting" className="pressable inline-flex items-center gap-1 rounded-full bg-[var(--brand)] px-2.5 py-0.5 text-[0.8125rem] font-semibold text-[var(--brand-ink)]" title={t('channels.tip.approvals')}>
                {t('channels.approvals', { n: data.approvals.waiting })}
              </Link>
            </li>
          )}
        </ul>
      </article>
    </div>
  )
}

function Chip({ icon, label, tip, testId, on = true }: { icon: React.ReactNode; label: string; tip: string; testId: string; on?: boolean }) {
  return (
    <li title={tip} data-testid={testId} className={cn('inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium', on ? 'text-[var(--color-ink)]' : 'text-[var(--color-ink-subtle)]')}>
      {icon}
      <span className="truncate">{label}</span>
    </li>
  )
}
