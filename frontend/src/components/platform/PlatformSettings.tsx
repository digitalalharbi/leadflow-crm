import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Undo2 } from 'lucide-react'
import { Badge, BoardGrid, Button, ErrorState, Input, Sheet, SkeletonCards, Tabs } from '@/components/ui'
import { apiGet, apiPatch } from '@/lib/api'
import { APP_GROUPS, settingLabelKey as labelKey } from '@/features/platformApps'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'
import { OptionChips } from '@/components/boards/FilterChips'
import { WslaStatusCard, type WslaStatus } from '@/components/platform/WslaStatusCard'

type SettingType = 'text' | 'secret' | 'bool' | 'int'
type Source = 'console' | 'server' | 'unset'

interface PlatformSettingRow {
  key: string
  group: string
  type: SettingType
  source: Source
  configured: boolean
  value: string | number | boolean | null
  mask?: string | null
  /** The named values a choice setting may take: drawn as chips, never a list. */
  options?: string[] | null
}

interface SettingsPayload {
  groups: string[]
  settings: PlatformSettingRow[]
  wsla?: WslaStatus
}

/** `null` in a draft means "hand this back to the server"; a string or boolean is the new value. */
type Draft = Record<string, string | boolean | null>

const SOURCE_TONE: Record<Source, 'success' | 'info' | 'neutral'> = { console: 'success', server: 'info', unset: 'neutral' }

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
  const [confirming, setConfirming] = useState(false)

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform-settings'],
    queryFn: () => apiGet<SettingsPayload>('/super-admin/settings'),
  })

  const save = useMutation({
    mutationFn: (values: Draft) => apiPatch<SettingsPayload>('/super-admin/settings', { values }),
    onSuccess: (next) => {
      queryClient.setQueryData(['platform-settings'], next)
      setDraft({})
      setConfirming(false)
      toast(t('platformAdmin.settings.saved'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (isLoading) return <SkeletonCards count={3} />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  // A provider's app has its own screen (Apps); what is left here is the platform's own plumbing.
  const groups = data.groups.filter((g) => !(APP_GROUPS as readonly string[]).includes(g))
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
        items={groups.map((g) => ({ key: g, label: t(`platformAdmin.settings.groups.${g}`), count: dirtyInGroup(g) || undefined }))}
      />

      {group === 'wsla' && data.wsla ? <WslaStatusCard wsla={data.wsla} /> : null}

      <BoardGrid min="18rem" testId="settings-grid">
          {rows.map((row) => {
            const label = t(`platformAdmin.settings.keys.${labelKey(row.key)}`)
            const pending = row.key in draft
            const cleared = pending && draft[row.key] === null
            const source: Source = cleared ? 'server' : row.source

            return (
              <div key={row.key} className={cn('min-w-0 space-y-1.5 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-3', pending && 'ring-2 ring-[var(--brand)]')} data-testid={`setting-${labelKey(row.key)}`}>
                <div className="flex flex-wrap items-center justify-between gap-x-2 gap-y-1">
                  <span className="min-w-0 break-words text-[0.9375rem] font-semibold">{label}</span>
                  <span className="ms-auto flex items-center gap-1.5">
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

                {row.options ? (
                  <OptionChips
                    label={label}
                    testId={`setting-options-${labelKey(row.key)}`}
                    options={row.options.map((o) => ({ key: o, label: t(`platformAdmin.settings.opt.${o}`) }))}
                    value={cleared ? '' : typeof draft[row.key] === 'string' ? (draft[row.key] as string) : String(row.value ?? '')}
                    onChange={(value) => set(row.key, value)}
                  />
                ) : row.type === 'bool' ? (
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
      </BoardGrid>

      <div className="flex justify-end gap-2">
        <Button variant="ghost" disabled={dirty === 0 || save.isPending} onClick={() => setDraft({})}>{t('platformAdmin.settings.discard')}</Button>
        <Button disabled={dirty === 0} onClick={() => setConfirming(true)} data-testid="settings-save">
          {t('platformAdmin.settings.save')}
        </Button>
      </div>
      <Sheet
        open={confirming}
        onClose={() => setConfirming(false)}
        title={t('platformAdmin.settings.confirmTitle')}
        busy={save.isPending}
        doneLabel={t('platformAdmin.settings.save')}
        onDone={() => save.mutate(draft)}
        testId="settings-confirm"
        steps={[{
          key: 'review', title: t('platformAdmin.settings.confirmTitle'), body: (
            <ul className="space-y-1 text-[0.9375rem]" data-testid="settings-confirm-list">
              {Object.entries(draft).map(([key, value]) => {
                const row = data.settings.find((r) => r.key === key)
                return (
                  <li key={key} className="flex min-w-0 items-center justify-between gap-2">
                    <span className="truncate font-medium" title={key}>{t(`platformAdmin.settings.keys.${labelKey(key)}`)}</span>
                    <span className="shrink-0 text-[var(--color-ink-muted)]">{value === null ? t('platformAdmin.settings.toServer') : row?.type === 'secret' ? '••••' : typeof value === 'boolean' ? t(value ? 'platformAdmin.settings.on' : 'platformAdmin.settings.off') : String(value).slice(0, 40)}</span>
                  </li>
                )
              })}
            </ul>
          ),
        }]}
      />
    </div>
  )
}


