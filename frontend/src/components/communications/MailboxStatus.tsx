import { useQuery } from '@tanstack/react-query'
import { Mail } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { MailboxHealthStrip, syncTone } from '@/components/email/MailboxHealthStrip'
import { CompactList, CompactRow, StatusStrip, buttonClasses } from '@/components/ui'
import { mailboxQuery, type MailboxConnection } from '@/features/mailbox'
import { ApiError } from '@/lib/api'

type MailboxTone = 'good' | 'warn' | 'bad'

function toneOf(c: MailboxConnection): MailboxTone {
  if (c.needs_reconnect || !c.connected) return 'bad'
  const sync = syncTone(c.health)

  return sync === 'bad' ? 'bad' : sync === 'warn' ? 'warn' : 'good'
}

/**
 * Every connected mailbox as a card: what state it is in, what is asked of whom, and the same token and read-freshness
 * strip the settings page draws. A workspace with none connected sends from the platform's address and says so. A person
 * who may not see the workspace's mailboxes (a 403) sees nothing here, never an error.
 */
export function MailboxStatus() {
  const { t, i18n } = useTranslation()
  const q = useQuery({ ...mailboxQuery, retry: false })
  if (q.error instanceof ApiError && q.error.status === 403) return null
  if (!q.data) return null
  const list = (q.data.mailboxes ?? []).filter((m) => m.connected || m.needs_reconnect)

  if (list.length === 0) {
    return (
      <StatusStrip
        testId="mailbox-none" tone="neutral" icon={Mail}
        label={t('mailStatus.title')} detail={`${t('mailStatus.noneWhat')} — ${t('mailStatus.noneDecision')}`}
        action={<Link to="/integrations" className={buttonClasses('secondary', 'sm')} data-testid="mailbox-connect">{t('mailStatus.connect')}</Link>}
      />
    )
  }

  return (
    <CompactList testId="mailbox-status" label={t('mailStatus.title')}>
      {list.map((m) => {
        const tone = toneOf(m)
        const what = m.needs_reconnect ? t('mailStatus.expired') : tone === 'bad' ? t('mailStatus.notReading') : tone === 'warn' ? t('mailStatus.slow') : t('mailStatus.reading')

        return (
          <CompactRow
            key={m.id} testId={`mailbox-card-${m.id}`} tone={tone} icon={Mail} mark={what}
            title={m.address ?? t(`mailStatus.provider.${m.provider}`)}
            subtitle={`${m.kind === 'personal' && m.owner ? m.owner.name : t(`mailStatus.kind.${m.kind}`)} — ${what}`}
            action={tone !== 'good' ? <Link to="/integrations" className={buttonClasses('secondary', 'sm')}>{t('mailStatus.fix')}</Link> : undefined}
          >
            <span className="hidden shrink-0 md:block"><MailboxHealthStrip health={m.health} reconnect={m.needs_reconnect} lang={i18n.language} /></span>
          </CompactRow>
        )
      })}
    </CompactList>
  )
}
