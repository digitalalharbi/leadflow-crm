import { AdAccountsChoice } from './AdAccountsChoice'
import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Hourglass, Link2, ShieldCheck, Unplug, X as XIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Drawer, Input } from '@/components/ui'
import { SnapchatForms } from './SnapchatForms'
import { LinkedInRealtime } from './LinkedInRealtime'
import {
  disconnectAdConnection, saveAdConnection, testAdConnection, authorizeAdConnection, useAdConnection,
} from '@/features/adConnections'
import type { AdPlatformKey } from '@/features/campaigns'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { Hint } from '@/components/boards/Hint'

/** The approval drawer of one ad platform: approve, choose accounts, and (only where a platform has no approval) the keys. */
export function ConnectDrawer({ platform, onClose, extra }: { platform: AdPlatformKey; onClose: () => void; /** Tools of the same source (pull now, catch-up) drawn under its accounts. */ extra?: React.ReactNode }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const { data } = useAdConnection(platform)
  const [values, setValues] = useState<Record<string, string>>({})
  const [accounts, setAccounts] = useState<string>('')

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['ad-connection', platform] })
    void queryClient.invalidateQueries({ queryKey: ['campaign-platforms'] })
  }

  const save = useMutation({
    mutationFn: async () => {
      const secretKeys = new Set([...(data?.required ?? []), 'app_id', 'secret', 'refresh_token', 'client_id', 'client_secret', 'login_customer_id'])
      const credentials = Object.fromEntries(Object.entries(values).filter(([k, v]) => secretKeys.has(k) && v.trim() !== ''))
      const ids = accounts.split(/[,\s]+/).map((s) => s.trim()).filter(Boolean)
      await saveAdConnection(platform, { credentials, config: ids.length ? { ...data?.config, account_ids: ids } : data?.config })
      return testAdConnection(platform)
    },
    onSuccess: (result) => {
      refresh()
      toast(result.ok ? t('adConnections.testOk', { count: result.accounts ?? 0 }) : (result.error ?? t('adConnections.testFailed')), result.ok ? 'success' : 'error')
      if (result.ok) onClose()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const approve = useMutation({
    mutationFn: () => authorizeAdConnection(platform),
    // Off to the platform; it sends the browser back to this page.
    onSuccess: (result) => window.location.assign(result.url),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const disconnect = useMutation({
    mutationFn: () => disconnectAdConnection(platform),
    onSuccess: (result) => {
      // Said once, in a toast: a platform that cannot be told still holds the grant until the person removes the app there.
      if (result?.revoke === 'unsupported' || result?.revoke === 'failed') toast(t(`adConnections.revoke.${result.revoke}`), 'info')
      refresh()
      onClose()
    },
  })

  const fields = [...(data?.required ?? []), ...(data?.optional ?? []).filter((k) => ['app_id', 'secret', 'refresh_token', 'client_id', 'client_secret', 'login_customer_id'].includes(k))]

  return (
    <Drawer
      open
      onClose={onClose}
      title={t('adConnections.drawerTitle', { platform: t(`platforms.${platform}`) })}
      description={t('adConnections.drawerHint')}
      testId="ad-connection-drawer"
      footer={
        <>
          {(data?.filled.length ?? 0) > 0 && !data?.stand_in && (
            <Button variant="ghost" icon={<Unplug className="size-4" />} loading={disconnect.isPending} onClick={() => disconnect.mutate()}>{t('adConnections.disconnect')}</Button>
          )}
          <Button variant="ghost" icon={<XIcon className="size-4" />} onClick={onClose}>{t('common.cancel')}</Button>
          {!data?.oauth?.supported && (
            <Button icon={<ShieldCheck className="size-4" />} loading={save.isPending} onClick={() => save.mutate()} data-testid="ad-connection-save">{t('adConnections.saveAndTest')}</Button>
          )}
        </>
      }
    >
      {data && (
        <div className="space-y-4">
          {data.oauth?.supported && data.app_state === 'missing' && (
            <div className="notice notice-warning flex items-center gap-2" title={t('adConnections.awaitingKeysHint')} data-testid="ad-connection-no-app">
              <Hourglass className="size-4 shrink-0" aria-hidden />
              {t('adConnections.awaitingKeys')}
            </div>
          )}
          {data.oauth?.available && (
            <div className="space-y-1.5">
              <Button className="w-full" icon={<Link2 className="size-4" />} loading={approve.isPending} onClick={() => approve.mutate()} data-testid="ad-connection-approve">
                {data.legacy_manual || data.reconnect?.needed ? t('adConnections.legacy') : t('adConnections.approve', { platform: t(`platforms.${platform}`) })}
              </Button>
              <Hint text={data.legacy_manual ? t('adConnections.legacyHint') : t('adConnections.approveHint')} />
            </div>
          )}
          {data.filled.length > 0 && <AdAccountsChoice platform={platform} />}
          {platform === 'linkedin' && data.filled.length > 0 && data.config.via === 'oauth' && <LinkedInRealtime />}
          {platform === 'snapchat' && data.filled.length > 0 && data.config.via === 'oauth' && <SnapchatForms />}
          {extra}
          {/* Where the platform's app is set up, a workspace only approves; keys are pasted only while there is no app. */}
          {!data.oauth?.supported && (
          <details open data-testid="ad-connection-manual">
          <summary className="t-label mb-3 cursor-pointer">{t('adConnections.manual')}</summary>
          <div className="space-y-4">
          {fields.map((key) => (
            <Input
              key={key}
              label={t(`adConnections.field.${key}`, { defaultValue: key })}
              type="password"
              autoComplete="off"
              dir="ltr"
              placeholder={data.filled.includes(key) ? '••••••••' : ''}
              value={values[key] ?? ''}
              onChange={(e) => setValues((v) => ({ ...v, [key]: e.target.value }))}
              data-testid={`field-${key}`}
            />
          ))}
          <Input
            label={t('adConnections.field.account_ids')}
            hint={t('adConnections.accountsHint')}
            dir="ltr"
            value={accounts || ((data.config.account_ids as string[] | undefined) ?? []).join(', ')}
            onChange={(e) => setAccounts(e.target.value)}
            data-testid="field-account_ids"
          />
          </div>
          </details>
          )}
        </div>
      )}
    </Drawer>
  )
}
