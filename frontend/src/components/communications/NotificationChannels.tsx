import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { MetricStrip } from '@/components/ui'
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
    <div className="space-y-1" data-testid="notification-channels">
      <MetricStrip
        testId="notification-channel-strip"
        items={[
          { key: 'nc-app', label: t('notifChannels.app'), value: t('notifChannels.on'), tone: 'good', hint: `${t('notifChannels.appWhat')} — ${t('notifChannels.appDecision')}` },
          { key: 'nc-email', label: t('notifChannels.email'), value: mail ? t('notifChannels.on') : t('notifChannels.optionalShort'), tone: mail ? 'good' : 'neutral', hint: mail ? t('notifChannels.alsoMail') : t('notifChannels.withoutMail') },
          { key: 'nc-whatsapp', label: t('notifChannels.whatsapp'), value: wa ? t('notifChannels.on') : t('notifChannels.optionalShort'), tone: wa ? 'good' : 'neutral', hint: wa ? t('notifChannels.alsoWa') : t('notifChannels.withoutWa') },
        ]}
      />
      {(!mail || !wa) && <Link to="/integrations" className="t-small inline-flex min-h-8 items-center font-semibold text-[var(--brand)] underline" data-testid="nc-setup">{t('notifChannels.setup')}</Link>}
    </div>
  )
}
