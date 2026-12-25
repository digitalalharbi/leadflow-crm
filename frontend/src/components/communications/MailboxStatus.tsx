import { useQuery } from '@tanstack/react-query'
import { Mail } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { MailboxHealthStrip, syncTone } from '@/components/email/MailboxHealthStrip'
import { BoardCard, BoardGrid, buttonClasses } from '@/components/ui'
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
      <BoardCard
        testId="mailbox-none"
        tone="neutral"
        icon={Mail}
        title={t('mailStatus.title')}
        what={t('mailStatus.noneWhat')}
        decision={t('mailStatus.noneDecision')}
        foot={<Link to="/integrations" className={buttonClasses('secondary', 'sm')} data-testid="mailbox-connect">{t('mailStatus.connect')}</Link>}
      />
    )
  }

  return (
    <BoardGrid testId="mailbox-status" min="18rem">
      {list.map((m) => {
        const tone = toneOf(m)

        return (
          <BoardCard
            key={m.id}
            testId={`mailbox-card-${m.id}`}
            tone={tone}
            icon={Mail}
            title={m.address ?? t(`mailStatus.provider.${m.provider}`)}
            subtitle={m.kind === 'personal' && m.owner ? m.owner.name : t(`mailStatus.kind.${m.kind}`)}
            what={m.needs_reconnect ? t('mailStatus.expired') : tone === 'bad' ? t('mailStatus.notReading') : tone === 'warn' ? t('mailStatus.slow') : t('mailStatus.reading')}
            decision={tone === 'good' ? t('mailStatus.okDecision') : t('mailStatus.reconnect')}
            foot={
              <>
                <div className="min-w-0 flex-1"><MailboxHealthStrip health={m.health} reconnect={m.needs_reconnect} lang={i18n.language} /></div>
                {tone !== 'good' && <Link to="/integrations" className={buttonClasses('secondary', 'sm')}>{t('mailStatus.fix')}</Link>}
              </>
            }
          />
        )
      })}
    </BoardGrid>
  )
}
