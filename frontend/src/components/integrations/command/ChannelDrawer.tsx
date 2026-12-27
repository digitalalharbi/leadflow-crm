import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { ApiKeysCard } from '@/components/integrations/ApiKeysCard'
import { CallSettingsCard } from '@/components/integrations/CallSettingsCard'
import { ConnectDrawer } from '@/components/integrations/AdConnectionsPanel'
import { CopyButton } from '@/components/integrations/SourceCard'
import { SheetSources } from '@/components/integrations/SheetSources'
import { UnmappedFormsBoard } from '@/components/integrations/UnmappedFormsBoard'
import { WebhooksCard } from '@/components/integrations/WebhooksCard'
import { DeadLetters } from '@/components/integrations/command/DeadLetters'
import { ChannelFacts } from '@/components/integrations/command/ChannelFacts'
import { ChannelRecommendation } from '@/components/integrations/command/ChannelRecommendation'
import { ReceiveNotice, SendDownNotice, SyncNotice } from '@/components/integrations/command/SendDownNotice'
import { SourceTools } from '@/components/integrations/command/SourceTools'
import { EmailSettingsCard } from '@/components/email/EmailSettingsCard'
import { MailboxCard } from '@/components/email/MailboxCard'
import { MessageTemplates } from '@/components/whatsapp/MessageTemplates'
import { WhatsappSettingsCard } from '@/components/whatsapp/WhatsappSettingsCard'
import { Button, Drawer, Modal } from '@/components/ui'
import { AD_KEYS } from '@/features/integrationCommand'
import type { HubChannel } from '@/features/integrationHub'
import type { AdPlatformKey } from '@/features/campaigns'
import { useApiError } from '@/hooks/useApiError'
import { apiPost } from '@/lib/api'
import { useUi } from '@/stores/ui'

/**
 * A channel's detail, opened from its card. Each channel's own settings component is the content (they are the working code: nothing here
 * is a second copy); the drawer only decides which one, so the page itself carries no setting. Owner-only channels render only when the
 * caller holds the integrations permission, which the page checks before it ever opens this.
 */
export function ChannelDrawer({ channel, onClose, onImport, projectId }: { channel: HubChannel | null; onClose: () => void; onImport: () => void; projectId: string | null }) {
  const { t } = useTranslation()
  const [secret, setSecret] = useState<{ url: string; secret: string } | null>(null)
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const connectWebhook = useMutation({
    mutationFn: async (provider: string) => {
      const created = await apiPost<{ integration: { id: string } }>('/integrations', { provider, ...(projectId && provider === 'generic_webhook' ? { defaults: { project_id: projectId } } : {}) })
      const endpoint = await apiPost<{ endpoint: { url: string }; secret: string }>(`/integrations/${created.integration.id}/webhooks`, {})

      return { url: endpoint.endpoint.url, secret: endpoint.secret }
    },
    onSuccess: (made) => { setSecret(made); void queryClient.invalidateQueries({ queryKey: ['integration-hub'] }) },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (!channel) return null

  if (AD_KEYS.includes(channel.key)) {
    return <ConnectDrawer platform={channel.key as AdPlatformKey} onClose={onClose} extra={<><ChannelFacts channel={channel} />{channel.integration_id && <DeadLetters channel={channel.key} />}{channel.integration_id && <SourceTools integrationId={channel.integration_id} provider={channel.key} />}</>} />
  }

  const name = t(`health.name.${channel.key}`, { defaultValue: channel.key })

  return (
    <>
      <Drawer open onClose={onClose} title={name} size="lg" testId="channel-drawer">
        <div className="space-y-3" data-testid={`drawer-${channel.key}`}>
          {channel.send_down && <SendDownNotice down={channel.send_down} />}
          <ChannelRecommendation channel={channel} />
          <ChannelFacts channel={channel} />
          {channel.integration_id && <DeadLetters channel={channel.key} />}
          {channel.sync?.reason && <SyncNotice sync={channel.sync} />}
          {channel.receive?.possible === false && <ReceiveNotice />}
          {channel.key === 'google_sheets' && <SheetSources onImportFile={onImport} />}
          {(channel.key === 'generic_webhook' || channel.key === 'landing_form' || channel.key === 'webhook_out') && (
            <>
              {channel.key === 'generic_webhook' && !channel.integration_id && (
                <Button loading={connectWebhook.isPending} onClick={() => connectWebhook.mutate('generic_webhook')} data-testid="connect-webhook">{t('ihub.action.connect')}</Button>
              )}
              <UnmappedFormsBoard />
              {/* The outbound subscriptions belong to the webhook channels; a landing page's drawer is about what it received. */}
              {channel.key !== 'landing_form' && <WebhooksCard />}
            </>
          )}
          {channel.key === 'whatsapp' && <><WhatsappSettingsCard /><MessageTemplates /></>}
          {channel.key === 'email' && <EmailSettingsCard />}
          {channel.key === 'mailbox' && <MailboxCard />}
          {channel.key === 'calls' && <CallSettingsCard />}
          {channel.key === 'api' && <ApiKeysCard />}
          {channel.integration_id && !AD_KEYS.includes(channel.key) && channel.key !== 'google_sheets' && channel.key !== 'whatsapp' && channel.key !== 'email' && channel.key !== 'mailbox' && channel.key !== 'calls' && (
            <SourceTools integrationId={channel.integration_id} provider={channel.key} />
          )}
        </div>
      </Drawer>
      <Modal open={Boolean(secret)} onClose={() => setSecret(null)} title={t('integrations.webhookUrl')} description={t('integrations.secretOnce')} footer={<Button onClick={() => setSecret(null)}>{t('common.close')}</Button>}>
        <div className="space-y-3" dir="ltr">
          {[secret?.url ?? '', secret?.secret ?? ''].map((value, i) => (
            <div key={i} className="flex items-center gap-2">
              <code className="min-w-0 flex-1 truncate rounded-[var(--radius-control)] bg-[var(--color-surface-sunken)] px-3 py-2 text-[0.875rem]" title={value}>{value}</code>
              <CopyButton value={value} />
            </div>
          ))}
        </div>
      </Modal>
    </>
  )
}
