import { useQuery } from '@tanstack/react-query'
import { BellRing, Mail, MessageCircle } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { BoardCard, BoardGrid } from '@/components/ui'
import { fetchChannels } from '@/features/communications'

/**
 * Where alerts can reach a person. Inside the product is always on and needs nothing from anyone; email and WhatsApp
 * are extras that depend on the workspace's channels. A channel that is not set up is said to be optional, never a
 * failure: the person loses nothing, because the bell and this page carry every alert either way.
 */
export function NotificationChannels() {
  const { t } = useTranslation()
  const q = useQuery({ queryKey: ['communication-channels'], queryFn: fetchChannels, staleTime: 60_000, retry: false })
  const mail = q.data?.email?.state
  const wa = q.data?.whatsapp?.state
  const live = (s?: string) => s === 'configured'

  return (
    <BoardGrid testId="notification-channels" min="14rem">
      <BoardCard testId="nc-app" tone="good" icon={BellRing} title={t('notifChannels.app')} what={t('notifChannels.appWhat')} decision={t('notifChannels.appDecision')} />
      <BoardCard
        testId="nc-email"
        tone={live(mail) ? 'good' : 'neutral'}
        icon={Mail}
        title={t('notifChannels.email')}
        what={live(mail) ? t('notifChannels.on') : t('notifChannels.optional')}
        decision={live(mail) ? t('notifChannels.alsoMail') : t('notifChannels.withoutMail')}
        foot={live(mail) ? undefined : <Link to="/integrations" className="btn btn-secondary btn-sm">{t('notifChannels.setup')}</Link>}
      />
      <BoardCard
        testId="nc-whatsapp"
        tone={live(wa) ? 'good' : 'neutral'}
        icon={MessageCircle}
        title={t('notifChannels.whatsapp')}
        what={live(wa) ? t('notifChannels.on') : t('notifChannels.optional')}
        decision={live(wa) ? t('notifChannels.alsoWa') : t('notifChannels.withoutWa')}
        foot={live(wa) ? undefined : <Link to="/integrations" className="btn btn-secondary btn-sm">{t('notifChannels.setup')}</Link>}
      />
    </BoardGrid>
  )
}
