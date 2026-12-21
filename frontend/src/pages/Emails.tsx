import { useSearchParams } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { PageHeader, Tabs } from '@/components/ui'
import { EmailStudio } from '@/components/email/EmailStudio'
import { EmailLog } from '@/components/email/EmailLog'
import { TemplateLibrary } from '@/components/messaging/TemplateLibrary'
import { DeliveryBoard } from '@/components/messaging/DeliveryBoard'
import { CampaignsPanel } from '@/components/email/CampaignsPanel'
import { EmailGallery } from '@/components/email/EmailGallery'

const TABS = ['templates', 'library', 'gallery', 'campaigns', 'delivery', 'log'] as const
type Tab = (typeof TABS)[number]

/** Customer messages in one place: the saved ones, the ready-made library, what became of what was sent, and the log. */
export function EmailsPage() {
  const { t } = useTranslation()
  const [params, setParams] = useSearchParams()
  const requested = params.get('tab')
  const tab: Tab = TABS.find((key) => key === requested) ?? 'templates'

  return (
    <div className="space-y-3">
      <PageHeader title={t('studio.title')} />
      <Tabs
        items={[
          { key: 'templates', label: t('studio.templates') },
          { key: 'library', label: t('messaging.library.title') },
          { key: 'gallery', label: t('emailGallery.title') },
          { key: 'campaigns', label: t('emailCampaigns.title') },
          { key: 'delivery', label: t('messaging.delivery') },
          { key: 'log', label: t('studio.log') },
        ]}
        value={tab}
        onChange={(next) => setParams(next === 'templates' ? {} : { tab: next }, { replace: true })}
        testId="emails-tabs"
      />
      {tab === 'log' ? <EmailLog /> : tab === 'library' ? <TemplateLibrary /> : tab === 'gallery' ? <EmailGallery /> : tab === 'campaigns' ? <CampaignsPanel /> : tab === 'delivery' ? <DeliveryBoard /> : <EmailStudio />}
    </div>
  )
}
