import { useQuery } from '@tanstack/react-query'
import { BellRing, Mail, MessageCircle } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { MetricPill } from '@/components/ui'
import { fetchChannels } from '@/features/communications'
import { can, useAuth } from '@/stores/auth'

const live = (s?: string) => s === 'configured'

/**
 * Where alerts can reach a person, as one row of marks (the longer wording on hover). Inside the product is always on
 * and needs nothing from anyone; email and WhatsApp are extras that depend on the workspace's channels. A channel that
 * is not set up is optional and neutral, never a failure: the bell and this page carry every alert either way.
 */
export function NotificationChannels() {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const q = useQuery({ queryKey: ['communication-channels'], queryFn: fetchChannels, staleTime: 60_000, retry: false, enabled: !can.external(user) })
  const mail = live(q.data?.email?.state)
  const wa = live(q.data?.whatsapp?.state)

  return (
    <div className="flex min-w-0 flex-wrap items-center gap-1.5" data-testid="notification-channels">
      <span title={`${t('notifChannels.appWhat')} — ${t('notifChannels.appDecision')}`} className="inline-flex min-w-0 max-w-full">
        <MetricPill testId="nc-app" icon={BellRing} tone="good" label={t('notifChannels.app')} value={t('notifChannels.on')} />
      </span>
      <span title={mail ? t('notifChannels.alsoMail') : t('notifChannels.withoutMail')} className="inline-flex min-w-0 max-w-full">
        <MetricPill testId="nc-email" icon={Mail} tone={mail ? 'good' : 'neutral'} label={t('notifChannels.email')} value={mail ? t('notifChannels.on') : t('notifChannels.optionalShort')} />
      </span>
      <span title={wa ? t('notifChannels.alsoWa') : t('notifChannels.withoutWa')} className="inline-flex min-w-0 max-w-full">
        <MetricPill testId="nc-whatsapp" icon={MessageCircle} tone={wa ? 'good' : 'neutral'} label={t('notifChannels.whatsapp')} value={wa ? t('notifChannels.on') : t('notifChannels.optionalShort')} />
      </span>
      {(!mail || !wa) && <Link to="/integrations" className="t-small inline-flex min-h-8 items-center font-semibold text-[var(--brand)] underline" data-testid="nc-setup">{t('notifChannels.setup')}</Link>}
    </div>
  )
}
