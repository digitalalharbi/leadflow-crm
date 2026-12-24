import { useEffect, useState } from 'react'
import { STATE_TONE, useIntegrationStates } from '@/features/integrationState'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Copy, MessageSquare, RefreshCw, Unplug } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import {
  disconnectWhatsapp, fetchWhatsappSettings, fetchWslaCaptures, rotateVerifyToken,
  rotateWslaWebhook, saveWhatsappSettings, testWhatsappConnection,
} from '@/features/conversations'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { Badge, Button, Card, CardBody, CardHeader, Input, Modal, Skeleton } from '@/components/ui'
import { Hint } from '@/components/boards/Hint'
import { ChannelStateStrip } from './ChannelStateStrip'
import { WhatsappTemplatesPanel } from './WhatsappTemplatesPanel'
import { WhatsappReviewQueue } from './WhatsappReviewQueue'

const STATUS_TONE = {
  connected: 'success',
  not_connected: 'neutral',
  configuration_required: 'warning',
  error: 'danger',
} as const

/**
 * Connecting a workspace to its own WhatsApp Business account.
 *
 * Secrets travel one way. The three token fields show whether a value is set,
 * never what it is, and saving one blank leaves what is stored alone — so
 * changing a phone number does not silently wipe an access token.
 */
export function WhatsappSettingsCard() {
  const state = useIntegrationStates().get('whatsapp')
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [form, setForm] = useState({
    phone_number_id: '',
    business_account_id: '',
    access_token: '',
    verify_token: '',
    app_secret: '',
    wsla_token: '',
  })
  const [provider, setProvider] = useState<'meta' | 'wsla'>('meta')
  const [wslaUrl, setWslaUrl] = useState<string | null>(null)
  const [capturesOpen, setCapturesOpen] = useState(false)
  const [templateCount, setTemplateCount] = useState<number | null>(null)
  const [rotated, setRotated] = useState<string | null>(null)
  const [disconnectOpen, setDisconnectOpen] = useState(false)
  const [copied, setCopied] = useState(false)

  const { data, isLoading } = useQuery({
    queryKey: ['whatsapp-settings'],
    queryFn: fetchWhatsappSettings,
  })

  // Only the non-secret fields come back, so only those are prefilled.
  useEffect(() => {
    if (data) {
      setForm((prev) => ({
        ...prev,
        phone_number_id: data.phone_number_id ?? '',
        business_account_id: data.business_account_id ?? '',
      }))
      setProvider(data.provider)
    }
  }, [data])

  const save = useMutation({
    mutationFn: () =>
      saveWhatsappSettings({
        provider,
        ...(provider === 'wsla'
          ? (form.wsla_token ? { wsla_token: form.wsla_token } : {})
          : { phone_number_id: form.phone_number_id || null, business_account_id: form.business_account_id || null }),
        // Blank means "leave it as it is", which is why they are omitted.
        ...(provider === 'meta' && form.access_token ? { access_token: form.access_token } : {}),
        ...(provider === 'meta' && form.verify_token ? { verify_token: form.verify_token } : {}),
        ...(provider === 'meta' && form.app_secret ? { app_secret: form.app_secret } : {}),
      }),
    onSuccess: () => {
      setForm((prev) => ({ ...prev, access_token: '', verify_token: '', app_secret: '', wsla_token: '' }))
      void queryClient.invalidateQueries({ queryKey: ['whatsapp-settings'] })
      toast(t('common.saved'), 'success')
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  const test = useMutation({
    mutationFn: testWhatsappConnection,
    onSuccess: (result) => {
      void queryClient.invalidateQueries({ queryKey: ['whatsapp-settings'] })
      if (result.templates) setTemplateCount(result.templates.length)
      toast(result.detail, result.ok ? 'success' : 'error')
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  const rotate = useMutation({
    mutationFn: rotateVerifyToken,
    onSuccess: (result) => {
      setRotated(result.verify_token)
      void queryClient.invalidateQueries({ queryKey: ['whatsapp-settings'] })
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  const rotateWsla = useMutation({
    mutationFn: rotateWslaWebhook,
    onSuccess: (result) => setWslaUrl(result.webhook_url),
    onError: (e) => toast(translateError(e), 'error'),
  })

  const captures = useQuery({
    queryKey: ['wsla-captures'],
    queryFn: fetchWslaCaptures,
    enabled: capturesOpen,
  })

  const disconnect = useMutation({
    mutationFn: disconnectWhatsapp,
    onSuccess: () => {
      setDisconnectOpen(false)
      void queryClient.invalidateQueries({ queryKey: ['whatsapp-settings'] })
      toast(t('whatsapp.disconnected'), 'success')
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  const copyWebhook = async () => {
    if (!data) return
    try {
      await navigator.clipboard.writeText(data.webhook_url)
      setCopied(true)
      setTimeout(() => setCopied(false), 1500)
    } catch {
      toast(t('common.copyFailed'), 'error')
    }
  }

  if (isLoading || !data) {
    return (
      <Card>
        <CardBody>
          <Skeleton className="h-40" />
        </CardBody>
      </Card>
    )
  }

  return (
    <>
      <Card data-testid="whatsapp-settings">
        <CardHeader
          title={
            <span className="flex items-center gap-2">
              <MessageSquare className="size-4 text-[var(--color-ink-muted)]" />
              {t('whatsapp.title')}
            </span>
          }
          description={t('whatsapp.subtitle')}
          action={
            // The ladder, not `data.status`: that said "connected" the moment a token
            // was typed, and said it beside the demo provider too.
            <Badge
              tone={state ? STATE_TONE[state] : STATUS_TONE[data.status]}
              testId="whatsapp-status"
            >
              {state ? t(`integrationState.${state}`) : t(`integrations.${camel(data.status)}`)}
            </Badge>
          }
        />
        <CardBody className="space-y-4">
          <ChannelStateStrip state={data.channel_state ?? 'not_configured'} last4={data.wsla_token_last4} hasToken={data.has_wsla_token} />

          {data.mode === 'mock' && (
            <p className="notice notice-warning">{t('whatsapp.mockNotice')}</p>
          )}

          {data.last_error && (
            <p className="notice notice-danger">{data.last_error}</p>
          )}

          <div className="flex gap-2" role="radiogroup">
            {(['meta', 'wsla'] as const).map((p) => (
              <Button
                key={p}
                variant={provider === p ? 'primary' : 'secondary'}
                size="sm"
                role="radio"
                aria-checked={provider === p}
                data-testid={`wa-provider-${p}`}
                onClick={() => setProvider(p)}
              >
                {t(p === 'meta' ? 'whatsapp.providerMeta' : 'whatsapp.providerWsla')}
              </Button>
            ))}
          </div>

          {provider === 'wsla' ? (
            <div className="space-y-3">
              <Input
                dir="ltr"
                type="password"
                autoComplete="off"
                label={t('whatsapp.wslaToken')}
                hint={
                  data.has_wsla_token
                    ? t('whatsapp.wslaTokenLast4', { last4: data.wsla_token_last4 ?? '' })
                    : t('whatsapp.secretMissing')
                }
                placeholder={data.has_wsla_token ? '••••••••••••' : ''}
                value={form.wsla_token}
                className="font-mono"
                data-testid="wa-wsla-token"
                onChange={(e) => setForm((p) => ({ ...p, wsla_token: e.target.value }))}
              />

              <div className="flex flex-wrap items-center gap-2 rounded-[var(--radius-card)] border border-[var(--color-line)] p-3">
                <p className="flex-1 text-[0.9375rem] font-medium">{t('whatsapp.wslaWebhookTitle')}</p>
                {templateCount !== null && (
                  <Badge tone="neutral">{t('whatsapp.wslaTemplates', { count: templateCount })}</Badge>
                )}
                <Button
                  variant="ghost"
                  size="sm"
                  onClick={() => rotateWsla.mutate()}
                  loading={rotateWsla.isPending}
                  disabled={!data.has_wsla_token}
                  data-testid="wa-wsla-rotate"
                >
                  <RefreshCw className="size-4" />
                  {t('whatsapp.wslaWebhookNew')}
                </Button>
                <Button
                  variant="ghost"
                  size="sm"
                  onClick={() => setCapturesOpen(true)}
                  disabled={!data.has_wsla_token}
                  data-testid="wa-wsla-captures"
                >
                  {t('whatsapp.wslaCaptures')}
                </Button>
              </div>
            </div>
          ) : (
          <>
          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              dir="ltr"
              label={t('whatsapp.phoneNumberId')}
              hint={t('whatsapp.phoneNumberIdHint')}
              value={form.phone_number_id}
              className="font-mono" data-testid="wa-phone-number-id"
              onChange={(e) => setForm((p) => ({ ...p, phone_number_id: e.target.value.replace(/\D/g, '') }))}
            />
            <Input
              dir="ltr"
              label={t('whatsapp.businessAccountId')}
              value={form.business_account_id}
              className="font-mono" data-testid="wa-business-account-id"
              onChange={(e) => setForm((p) => ({ ...p, business_account_id: e.target.value.replace(/\D/g, '') }))}
            />
          </div>

          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              dir="ltr"
              type="password"
              autoComplete="off"
              label={t('whatsapp.accessToken')}
              hint={data.has_access_token ? t('whatsapp.secretStored') : t('whatsapp.secretMissing')}
              placeholder={data.has_access_token ? '••••••••••••' : ''}
              value={form.access_token}
              className="font-mono" data-testid="wa-access-token"
              onChange={(e) => setForm((p) => ({ ...p, access_token: e.target.value }))}
            />
            <Input
              dir="ltr"
              type="password"
              autoComplete="off"
              label={t('whatsapp.appSecret')}
              hint={data.has_app_secret ? t('whatsapp.secretStored') : t('whatsapp.appSecretHint')}
              placeholder={data.has_app_secret ? '••••••••••••' : ''}
              value={form.app_secret}
              className="font-mono" data-testid="wa-app-secret"
              onChange={(e) => setForm((p) => ({ ...p, app_secret: e.target.value }))}
            />
          </div>

          <div className="rounded-[var(--radius-card)] border border-[var(--color-line)] p-3">
            <p className="text-[0.9375rem] font-medium">{t('whatsapp.webhookTitle')} <Hint text={t('whatsapp.webhookHint')} /></p>

            <div className="mt-2 flex items-center gap-2">
              <code dir="ltr" className="flex-1 truncate rounded-[var(--radius-control)] bg-[var(--color-surface-sunken)] px-2 py-1.5 text-xs">
                {data.webhook_url}
              </code>
              <Button variant="ghost" size="sm" onClick={copyWebhook} aria-label={t('common.copy')}>
                {copied ? <Check className="size-4 text-[var(--color-status-won)]" /> : <Copy className="size-4" />}
              </Button>
            </div>

            <div className="mt-3 flex flex-wrap items-center gap-2">
              <Input
                dir="ltr"
                type="password"
                autoComplete="off"
                containerClassName="flex-1"
                label={t('whatsapp.verifyToken')}
                hint={data.has_verify_token ? t('whatsapp.secretStored') : t('whatsapp.secretMissing')}
                placeholder={data.has_verify_token ? '••••••••••••' : ''}
                value={form.verify_token}
                data-testid="wa-verify-token"
                onChange={(e) => setForm((p) => ({ ...p, verify_token: e.target.value }))}
              />
              <Button
                variant="ghost"
                className="mt-6"
                onClick={() => rotate.mutate()}
                loading={rotate.isPending}
                data-testid="wa-rotate"
              >
                <RefreshCw className="size-4" />
                {t('whatsapp.rotate')}
              </Button>
            </div>
          </div>

          </>
          )}

          {provider === 'wsla' && data.has_wsla_token && (
            <>
              <WhatsappTemplatesPanel />
              <WhatsappReviewQueue />
            </>
          )}

          <div className="flex flex-wrap gap-2">
            <Button onClick={() => save.mutate()} loading={save.isPending} data-testid="wa-save">
              {t('common.save')}
            </Button>
            <Button variant="secondary" onClick={() => test.mutate()} loading={test.isPending} data-testid="wa-test">
              {t('whatsapp.test')}
            </Button>
            {data.status !== 'not_connected' && (
              <Button variant="ghost" onClick={() => setDisconnectOpen(true)} data-testid="wa-disconnect">
                <Unplug className="size-4" />
                {t('whatsapp.disconnect')}
              </Button>
            )}
          </div>
        </CardBody>
      </Card>

      <Modal
        open={Boolean(rotated)}
        onClose={() => setRotated(null)}
        title={t('whatsapp.verifyToken')}
        description={t('whatsapp.rotateNotice')}
        footer={<Button onClick={() => setRotated(null)}>{t('common.close')}</Button>}
      >
        <code dir="ltr" className="block break-all rounded-[var(--radius-control)] bg-[var(--color-surface-sunken)] p-3 text-sm">
          {rotated}
        </code>
      </Modal>

      <Modal
        open={Boolean(wslaUrl)}
        onClose={() => setWslaUrl(null)}
        title={t('whatsapp.wslaWebhookTitle')}
        description={t('whatsapp.wslaWebhookNotice')}
        footer={<Button onClick={() => setWslaUrl(null)}>{t('common.close')}</Button>}
      >
        <code dir="ltr" className="block break-all rounded-[var(--radius-control)] bg-[var(--color-surface-sunken)] p-3 text-sm">
          {wslaUrl}
        </code>
      </Modal>

      <Modal
        open={capturesOpen}
        onClose={() => setCapturesOpen(false)}
        title={t('whatsapp.wslaCaptures')}
        footer={<Button onClick={() => setCapturesOpen(false)}>{t('common.close')}</Button>}
      >
        {captures.data && captures.data.captures.length === 0 ? (
          <p className="text-sm text-[var(--color-ink-muted)]">{t('whatsapp.wslaCapturesEmpty')}</p>
        ) : (
          <pre dir="ltr" className="max-h-[50vh] overflow-auto whitespace-pre-wrap break-all rounded-[var(--radius-control)] bg-[var(--color-surface-sunken)] p-3 text-xs">
            {JSON.stringify(captures.data?.captures.slice(0, 5).map((c) => c.payload) ?? [], null, 2)}
          </pre>
        )}
      </Modal>

      <Modal
        open={disconnectOpen}
        onClose={() => setDisconnectOpen(false)}
        title={t('whatsapp.disconnect')}
        description={t('whatsapp.disconnectWarning')}
        footer={
          <>
            <Button variant="ghost" onClick={() => setDisconnectOpen(false)}>{t('common.cancel')}</Button>
            <Button
              variant="danger"
              onClick={() => disconnect.mutate()}
              loading={disconnect.isPending}
              data-testid="wa-disconnect-confirm"
            >
              {t('whatsapp.disconnect')}
            </Button>
          </>
        }
      >
        <p className="text-sm text-[var(--color-ink-muted)]">{t('whatsapp.disconnectDetail')}</p>
      </Modal>
    </>
  )
}

function camel(status: string) {
  return status.replace(/_([a-z])/g, (_, c: string) => c.toUpperCase())
}
