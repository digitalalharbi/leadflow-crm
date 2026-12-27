import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Navigate, useSearchParams } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { ApprovalsBoard } from '@/components/communications/ApprovalsBoard'
import { CentreBoard } from '@/components/communications/CentreBoard'
import { DigestCentre } from '@/components/communications/DigestCentre'
import { ConversationsBoard } from '@/components/communications/ConversationsBoard'
import { ReplyQualityStrip } from '@/components/communications/ReplyQualityStrip'
import { CampaignsPanel } from '@/components/email/CampaignsPanel'
import { EmailGallery } from '@/components/email/EmailGallery'
import { EmailLog } from '@/components/email/EmailLog'
import { EmailStudio } from '@/components/email/EmailStudio'
import { WhatsappCentre } from '@/components/communications/WhatsappCentre'
import { DeliveryBoard } from '@/components/messaging/DeliveryBoard'
import { TemplateLibrary } from '@/components/messaging/TemplateLibrary'
import { PageHeader, Tabs } from '@/components/ui'
import { fetchCentre } from '@/features/communications'
import { useMailboxReturn } from '@/hooks/useMailboxReturn'
import { can, useAuth } from '@/stores/auth'
import { cn } from '@/lib/cn'

/** The pages of the centre; the three kinds of saved message share one tab, told apart by a chip row inside it. */
const TABS = ['conversations', 'approvals', 'studio', 'campaigns', 'whatsapp', 'delivery', 'log', 'digests'] as const
type Page = (typeof TABS)[number]
/** What each address is for: `/inbox` is the people (conversations, what waits for a yes, channel state, what reached them); `/emails` is the messages (saved messages, campaigns, the log). */
const INBOX_PAGES: readonly Page[] = ['conversations', 'approvals', 'whatsapp', 'delivery']
const STUDIO_TABS = ['templates', 'library', 'gallery'] as const
type Studio = (typeof STUDIO_TABS)[number]

/** Older links (`/emails?tab=library`) keep working: a studio kind names the studio tab and the kind inside it. */
function resolve(requested: string | null, fallback: Page): { page: Page; studio: Studio } {
  if ((STUDIO_TABS as readonly string[]).includes(requested ?? '')) return { page: 'studio', studio: requested as Studio }
  if ((TABS as readonly string[]).includes(requested ?? '')) return { page: requested as Page, studio: 'templates' }

  return { page: fallback, studio: 'templates' }
}

/**
 * Email, WhatsApp and the inbox as one place. The top is the board of what needs a person now (decision cards that
 * open the list they counted); under it, pill tabs: the conversations, what waits for approval before it can reach a
 * customer, the saved messages, campaigns, delivery truth and the log. Both addresses (`/inbox`, `/emails`) open this
 * same centre — they differ only in the tab they land on.
 */
export function CommunicationsCentre({ landing }: { landing: Page }) {
  const { t } = useTranslation()
  const user = useAuth((s) => s.user)
  const [params, setParams] = useSearchParams()
  useMailboxReturn()
  const { page, studio } = resolve(params.get('tab'), landing)
  const inbox = landing === 'conversations'
  const [deck, setDeck] = useState<'chats' | 'state'>('chats')
  const centre = useQuery({ queryKey: ['communications-centre'], queryFn: fetchCentre, staleTime: 30_000, refetchInterval: 60_000 })

  const count = (key: string) => centre.data?.cards?.find((card) => card.key === key)?.count ?? undefined
  const automation = can.has(user, 'automation.view')
  const manager = can.seeAllLeads(user)
  const integrations = can.has(user, 'integrations.view')

  const go = (next: string) => {
    // Conversations is the default tab, so it is the one address with no `tab`; the list's own chips travel only with it.
    setParams(next === 'conversations' ? {} : { tab: next }, { replace: true })
  }

  // A link to a tab that lives at the other address (`/inbox?tab=campaigns`, `/emails?tab=delivery`) follows it there.
  const belongsHere = INBOX_PAGES.includes(page) === inbox
  const requested = params.get('tab')
  if (!belongsHere) return <Navigate to={`${inbox ? '/emails' : '/inbox'}${requested ? `?tab=${requested}` : ''}`} replace />

  const all = [
    { key: 'conversations', label: t('centre.tab.conversations'), count: count('waiting') },
    ...(automation && manager ? [{ key: 'approvals', label: t('centre.tab.approvals'), count: count('approvals') }] : []),
    ...(automation ? [
      { key: 'studio', label: t('centre.tab.studio') },
      // Campaigns and their audience are the team's: the server refuses them to anyone who does not see every lead.
      ...(manager ? [{ key: 'campaigns', label: t('centre.tab.campaigns'), count: count('campaigns') }] : []),
      // The channel settings and the mailbox are read through the integrations route.
      ...(integrations ? [
        { key: 'whatsapp', label: t('centre.tab.whatsapp') },
        { key: 'delivery', label: t('centre.tab.delivery'), count: count('failed') },
      ] : []),
    ] : []),
    // The log names each customer and address: it needs the right to see leads, not only the studio's.
    ...(automation && can.has(user, 'leads.view') ? [{ key: 'log', label: t('centre.tab.log') }] : []),
    // The workspace's summaries: what goes to people's inboxes is the admin's to set, so the tab is theirs.
    ...(can.manageTenant(user) ? [{ key: 'digests', label: t('centre.tab.digests') }] : []),
  ] as { key: Page; label: string; count?: number }[]
  const items = all.filter((item) => INBOX_PAGES.includes(item.key) === inbox)

  return (
    <div className="space-y-3" data-testid="communications-centre">
      <PageHeader title={t(inbox ? 'centre.title' : 'centre.studioTitle')} />
      {/* On a phone the conversations and the state of the channels (what waits, what failed, reply quality) are one panel
          the chips switch; both stay mounted, and from lg they sit one above the other as before. */}
      {inbox && page === 'conversations' && (
        <OptionChips label={t('centre.title')} testId="centre-deck" value={deck} onChange={(k) => setDeck(k as 'chats' | 'state')} className="lg:hidden"
          options={[{ key: 'chats', label: t('centre.tab.conversations') }, { key: 'state', label: t('centre.deck.state') }]} />
      )}
      {inbox && <div className={cn(page === 'conversations' && deck !== 'state' && 'max-lg:hidden')}><CentreBoard /></div>}
      <Tabs items={items} value={page} onChange={go} testId="centre-tabs" />

      {page === 'conversations' && (
        <>
          {can.viewReports(user) && <div className={cn(inbox && deck !== 'state' && 'max-lg:hidden')}><ReplyQualityStrip /></div>}
          <div className={cn(inbox && deck === 'state' && 'max-lg:hidden')}><ConversationsBoard /></div>
        </>
      )}
      {page === 'approvals' && <ApprovalsBoard />}
      {page === 'studio' && (
        <div className="space-y-3">
          <OptionChips
            label={t('centre.studio.kind')}
            testId="studio-kind"
            value={studio}
            onChange={(key) => setParams({ tab: key }, { replace: true })}
            options={STUDIO_TABS.map((key) => ({ key, label: t(`centre.studio.${key}`) }))}
          />
          {studio === 'library' ? <TemplateLibrary /> : studio === 'gallery' ? <EmailGallery /> : <EmailStudio />}
        </div>
      )}
      {page === 'campaigns' && manager && <CampaignsPanel />}
      {page === 'whatsapp' && <WhatsappCentre />}
      {page === 'delivery' && <DeliveryBoard />}
      {page === 'log' && can.has(user, 'leads.view') && <EmailLog />}
      {page === 'digests' && can.manageTenant(user) && <DigestCentre />}
    </div>
  )
}
