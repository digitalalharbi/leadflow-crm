import { useSearchParams } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { PageHeader, Tabs } from '@/components/ui'
import { EmailStudio } from '@/components/email/EmailStudio'
import { EmailLog } from '@/components/email/EmailLog'

/** Customer email in one place: the saved emails, and what happened to the ones that went. */
export function EmailsPage() {
  const { t } = useTranslation()
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') === 'log' ? 'log' : 'templates'

  return (
    <div className="space-y-3">
      <PageHeader title={t('studio.title')} />
      <Tabs
        items={[{ key: 'templates', label: t('studio.templates') }, { key: 'log', label: t('studio.log') }]}
        value={tab}
        onChange={(next) => setParams(next === 'log' ? { tab: next } : {}, { replace: true })}
        testId="emails-tabs"
      />
      {tab === 'log' ? <EmailLog /> : <EmailStudio />}
    </div>
  )
}
