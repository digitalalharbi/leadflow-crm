import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { PlugZap, Undo2 } from 'lucide-react'
import { Badge, Button, Card, CardBody, ErrorState, Input, SkeletonCards, Tabs } from '@/components/ui'
import { apiGet, apiPatch, apiPost } from '@/lib/api'
import { CapabilityChips } from '@/components/integrations/CapabilityChips'
import type { CapabilityRow } from '@/features/integrationCapabilities'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'

type SettingType = 'text' | 'secret' | 'bool' | 'int'
type Source = 'console' | 'server' | 'unset'

interface PlatformSettingRow {
  key: string
  group: string
  type: SettingType
  source: Source
  configured: boolean
  value: string | number | boolean | null
}

type CheckCode = 'accepted' | 'rejected' | 'incomplete' | 'unchecked' | 'unreachable'

/** One platform app: what it still lacks, the last answer from the platform, and what the product does with it. */
interface AppState {
  required: string[]
  missing: string[]
  ready: boolean
  last_check: { code: CheckCode; at: string } | null
  capabilities: Record<string, CapabilityRow>
}

const CHECK_TONE: Record<CheckCode, 'success' | 'danger' | 'warning' | 'neutral'> = {
  accepted: 'success', rejected: 'danger', unreachable: 'warning', incomplete: 'warning', unchecked: 'neutral',
}

interface SettingsPayload {
  apps?: Record<string, AppState>
  groups: string[]
  settings: PlatformSettingRow[]
  /** The return addresses to register in each platform's developer console. */
  callbacks?: Record<string, string[]>
}

/** `null` in a draft means "hand this back to the server"; a string or boolean is the new value. */
type Draft = Record<string, string | boolean | null>

const SOURCE_TONE: Record<Source, 'success' | 'info' | 'neutral'> = { console: 'success', server: 'info', unset: 'neutral' }

/** i18n keys cannot hold dots, so `meta.app_id` is looked up as `meta_app_id`. */
const labelKey = (key: string) => key.replaceAll('.', '_')

/**
 * The platform's own settings — what used to need a hand on the server. A value saved here wins over the server's
 * environment; "back to server" removes it. A secret is never shown: the field says only that one is set, and typing
 * into it replaces it.
 */
export function PlatformSettings() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [group, setGroup] = useState<string>('marketing')
  const [draft, setDraft] = useState<Draft>({})

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform-settings'],
    queryFn: () => apiGet<SettingsPayload>('/super-admin/settings'),
  })

  const save = useMutation({
    mutationFn: (values: Draft) => apiPatch<SettingsPayload>('/super-admin/settings', { values }),
    onSuccess: (next) => {
      queryClient.setQueryData(['platform-settings'], next)
      setDraft({})
      toast(t('platformAdmin.settings.saved'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const test = useMutation({
    mutationFn: (g: string) => apiPost<{ result: { code: CheckCode }; apps: Record<string, AppState> }>(`/super-admin/settings/${g}/test`),
    onSuccess: (reply) => {
      queryClient.setQueryData<SettingsPayload>(['platform-settings'], (current) => (current ? { ...current, apps: reply.apps } : current))
      toast(t(`platformAdmin.settings.check.${reply.result.code}`), reply.result.code === 'accepted' ? 'success' : 'info')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (isLoading) return <SkeletonCards count={3} />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  const rows = data.settings.filter((row) => row.group === group)
  const dirtyInGroup = (g: string) => data.settings.filter((row) => row.group === g && row.key in draft).length
  const dirty = Object.keys(draft).length

  const set = (key: string, value: string | boolean | null) => setDraft((current) => ({ ...current, [key]: value }))
  const undo = (key: string) => setDraft((current) => Object.fromEntries(Object.entries(current).filter(([k]) => k !== key)))

  return (
    <div className="space-y-3" data-testid="platform-settings">
      <Tabs
        testId="platform-settings-groups"
        value={group}
        onChange={setGroup}
        items={data.groups.map((g) => ({ key: g, label: t(`platformAdmin.settings.groups.${g}`), count: dirtyInGroup(g) || undefined }))}
      />

      {data.apps?.[group] && (
        <AppStrip
          group={group}
          app={data.apps[group]}
          testing={test.isPending}
          dirty={dirtyInGroup(group) > 0}
          onTest={() => test.mutate(group)}
        />
      )}

      <Card>
        <CardBody className="grid gap-4 md:grid-cols-2">
          {rows.map((row) => {
            const label = t(`platformAdmin.settings.keys.${labelKey(row.key)}`)
            const pending = row.key in draft
            const cleared = pending && draft[row.key] === null
            const source: Source = cleared ? 'server' : row.source

            return (
              <div key={row.key} className={cn('space-y-1.5', pending && 'rounded-[var(--radius-md)] ring-1 ring-[var(--brand)] ring-offset-4 ring-offset-[var(--color-surface)]')} data-testid={`setting-${labelKey(row.key)}`}>
                <div className="flex items-center justify-between gap-2">
                  <span className="text-[0.9375rem] font-semibold">{label}</span>
                  <span className="flex items-center gap-1.5">
                    <Badge tone={SOURCE_TONE[source]}>
                      {row.type === 'secret' && source !== 'unset' ? t('platformAdmin.settings.secretSet') : t(`platformAdmin.settings.${source}`)}
                    </Badge>
                    {(row.source === 'console' && !cleared) || pending ? (
                      <Button
                        size="sm"
                        variant="ghost"
                        icon={<Undo2 className="size-4" />}
                        onClick={() => (pending ? undo(row.key) : set(row.key, null))}
                        data-testid={`setting-reset-${labelKey(row.key)}`}
                      >
                        {pending ? t('platformAdmin.settings.discard') : t('platformAdmin.settings.toServer')}
                      </Button>
                    ) : null}
                  </span>
                </div>

                {row.type === 'bool' ? (
                  <div className="flex gap-2" role="group" aria-label={label}>
                    {[true, false].map((on) => {
                      const current = pending && !cleared ? draft[row.key] === on : row.value === on
                      return (
                        <Button
                          key={String(on)}
                          size="sm"
                          variant={current ? 'primary' : 'outline'}
                          onClick={() => set(row.key, on)}
                          aria-pressed={current}
                          data-testid={`setting-${labelKey(row.key)}-${on ? 'on' : 'off'}`}
                        >
                          {t(on ? 'platformAdmin.settings.on' : 'platformAdmin.settings.off')}
                        </Button>
                      )
                    })}
                  </div>
                ) : (
                  <Input
                    aria-label={label}
                    dir="ltr"
                    type={row.type === 'secret' ? 'password' : row.type === 'int' ? 'number' : 'text'}
                    autoComplete="off"
                    placeholder={row.type === 'secret' && row.configured ? '••••••••' : undefined}
                    value={cleared ? '' : typeof draft[row.key] === 'string' ? (draft[row.key] as string) : row.type === 'secret' ? '' : String(row.value ?? '')}
                    onChange={(event) => set(row.key, event.target.value)}
                    data-testid={`setting-input-${labelKey(row.key)}`}
                  />
                )}
              </div>
            )
          })}
        </CardBody>
      </Card>

      {(data.callbacks?.[group]?.length ?? 0) > 0 && (
        <Card data-testid="settings-callbacks">
          <CardBody className="space-y-2">
            <p className="text-[0.9375rem] font-semibold">{t('platformAdmin.settings.callbacks')}</p>
            <p className="t-caption">{t('platformAdmin.settings.callbacksHint')}</p>
            {data.callbacks![group].map((url) => (
              <div key={url} className="flex items-center gap-2">
                <code className="min-w-0 flex-1 break-all rounded-md bg-[var(--color-surface-sunken)] p-2 text-[0.8125rem]" dir="ltr">{url}</code>
                <Button size="sm" variant="outline" onClick={() => void navigator.clipboard.writeText(url).then(() => toast(t('common.saved'), 'success'))}>
                  {t('platformAdmin.settings.copy')}
                </Button>
              </div>
            ))}
          </CardBody>
        </Card>
      )}

      <div className="flex justify-end gap-2">
        <Button variant="ghost" disabled={dirty === 0 || save.isPending} onClick={() => setDraft({})}>{t('platformAdmin.settings.discard')}</Button>
        <Button disabled={dirty === 0} loading={save.isPending} onClick={() => save.mutate(draft)} data-testid="settings-save">
          {t('platformAdmin.settings.save')}
        </Button>
      </div>
    </div>
  )
}


/**
 * The app's state at a glance: keys complete or not, the platform's last answer, and a test. Test is offered only on
 * saved keys: an unsaved draft would be testing something the server does not have yet.
 */
function AppStrip({ group, app, testing, dirty, onTest }: { group: string; app: AppState; testing: boolean; dirty: boolean; onTest: () => void }) {
  const { t } = useTranslation()

  return (
    <Card data-testid={`app-strip-${group}`}>
      <CardBody className="flex flex-wrap items-center gap-2">
        <Badge tone={app.ready ? 'success' : 'warning'} testId="app-keys-state">
          {app.ready ? t('platformAdmin.settings.keysComplete') : t('platformAdmin.settings.keysMissing', { count: app.missing.length })}
        </Badge>
        {app.last_check && <Badge tone={CHECK_TONE[app.last_check.code]} testId="app-last-check">{t(`platformAdmin.settings.check.${app.last_check.code}`)}</Badge>}
        <span className="flex-1" />
        {Object.entries(app.capabilities).map(([platform, row]) => <CapabilityChips key={platform} row={row} />)}
        <Button size="sm" variant="outline" icon={<PlugZap className="size-4" />} loading={testing} disabled={!app.ready || dirty} onClick={onTest} data-testid="app-test">
          {t('platformAdmin.settings.test')}
        </Button>
      </CardBody>
    </Card>
  )
}
