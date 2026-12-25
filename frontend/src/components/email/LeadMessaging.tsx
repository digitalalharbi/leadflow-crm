import { useEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { History, Mail, MessageCircle } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { BoardCard, BoardGrid, Card, CardBody } from '@/components/ui'
import type { Tone } from '@/components/visual/tones'
import { formatLastSeen } from '@/lib/format'
import { Conversation } from '@/components/whatsapp/Conversation'
import { EmailPanel } from '@/components/email/EmailPanel'
import { ContactTimeline } from '@/components/inbox/ContactTimeline'
import type { Lead } from '@/types/api'

/**
 * One place for everything said to a lead.
 *
 * WhatsApp opens first because it is where the conversation is; email is one
 * press away rather than a second card further down a page that already has to
 * be scrolled. The choice is remembered for the visit, not across leads — a rep
 * working a list should land on the same channel they were just using.
 */
let lastChannel: 'whatsapp' | 'email' = 'whatsapp'

/** The channel last used in this visit, so a page that controls the tabs starts on it too. */
export const rememberedChannel = (): 'whatsapp' | 'email' => lastChannel

export function LeadMessaging({
  lead,
  channel: controlled,
  onChannel,
  initialView,
}: {
  lead: Lead
  /** A link (a notification about a reply) can open the screen on the conversation it is about. */
  initialView?: 'timeline' | 'whatsapp' | 'email'
  /** Set by a parent that also has buttons which open a channel (the lead's action dock). */
  channel?: 'whatsapp' | 'email'
  onChannel?: (channel: 'whatsapp' | 'email') => void
}) {
  const { t, i18n } = useTranslation()
  const [, setOwn] = useState<'whatsapp' | 'email'>(lastChannel)
  // The whole timeline first: one list for the person, the channels one press away.
  const [view, setView] = useState<'timeline' | 'whatsapp' | 'email'>(initialView ?? 'timeline')

  // A button elsewhere on the page (the action dock) that opens a channel shows that channel, not the timeline.
  const seen = useRef(controlled)
  useEffect(() => {
    if (controlled && controlled !== seen.current) setView(controlled)
    seen.current = controlled
  }, [controlled])

  const choose = (next: 'timeline' | 'whatsapp' | 'email') => {
    setView(next)
    if (next === 'timeline') return
    lastChannel = next
    setOwn(next)
    onChannel?.(next)
  }

  const channels: Array<{ key: 'timeline' | 'whatsapp' | 'email'; title: string; icon: LucideIcon; tone: Tone; what: string; decision: string }> = [
    { key: 'timeline', title: t('timeline.title'), icon: History, tone: 'neutral', what: lead.last_contact_at ? formatLastSeen(lead.last_contact_at, i18n.language) : '—', decision: t('leadView.timeline') },
    { key: 'whatsapp', title: t('whatsapp.channel'), icon: MessageCircle, tone: lead.whatsapp || lead.phone ? 'good' : 'neutral', what: lead.whatsapp ?? lead.phone ?? '—', decision: t('work.buttons.whatsapp') },
    { key: 'email', title: t('email.channel'), icon: Mail, tone: lead.email ? 'good' : 'neutral', what: lead.email ?? '—', decision: t('email.send') },
  ]

  return (
    <div className="space-y-3" data-testid="lead-messaging">
      {/* Three channels as cards: what we hold for each, and the move. The chosen one opens below. */}
      <BoardGrid min="12rem" testId="messaging-tabs">
        {channels.map((c) => (
          <BoardCard
            key={c.key}
            testId={`messaging-card-${c.key}`}
            title={c.title}
            icon={c.icon}
            tone={c.tone}
            active={view === c.key}
            onOpen={() => choose(c.key)}
            openTestId={c.key === 'timeline' ? 'messaging-open-timeline' : `tab-${c.key}`}
            wholeCard
            what={<bdi dir="auto">{c.what}</bdi>}
            decision={c.decision}
            attrs={{ 'data-selected': String(view === c.key) }}
          />
        ))}
      </BoardGrid>

      {view === 'timeline' ? (
        <Card data-testid="timeline-card">
          <CardBody>
            <ContactTimeline leadId={lead.id} />
          </CardBody>
        </Card>
      ) : view === 'whatsapp' ? (
        <Conversation lead={lead} />
      ) : (
        <Card data-testid="email-card">
          <CardBody>
            <EmailPanel lead={lead} />
          </CardBody>
        </Card>
      )}
    </div>
  )
}
