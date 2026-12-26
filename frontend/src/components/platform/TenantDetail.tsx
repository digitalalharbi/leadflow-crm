import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowRight, ArrowLeft, LifeBuoy, Power, ShieldCheck, UserCog } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiGet, apiPatch, apiPost, tokenStorage } from '@/lib/api'
import { HOME } from '@/lib/routes'
import { stashPlatformToken } from '@/lib/support'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'
import { formatDate, formatLastSeen, initials } from '@/lib/format'
import { Button, ErrorState, Input, Modal, Sheet, Skeleton, SkeletonCards } from '@/components/ui'
import { Hint } from '@/components/boards/Hint'
import { ManualLinkDialog } from '@/components/account/ManualLinkDialog'
import { StateFlowCard } from '@/components/status'
import { SubscriptionManager } from '@/components/platform/SubscriptionManager'
import type { TenantSummary, UserRole } from '@/types/api'

interface TenantUser {
  id: string
  name: string
  email: string
  role: UserRole | null
  is_active: boolean
  is_owner?: boolean
  last_login_at: string | null
}

/**
 * One company, as a page of its own (it was a dialog over a list). The subscription is the main block; beside it two
 * decision cards in the card logic: what the company is doing now, and what the owner may decide about it (suspend or
 * reactivate, enter as support). The people who can sign in come last, as person cards with their own actions.
 */
export function TenantDetail({ tenantId }: { tenantId: string }) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [manualLink, setManualLink] = useState<string | null>(null)

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform-tenant', tenantId],
    queryFn: () => apiGet<{ tenant: TenantSummary; users: TenantUser[] }>(`/super-admin/tenants/${tenantId}`),
  })

  const refresh = () => {
    for (const key of ['platform-tenants', 'platform-org-board', 'platform-stats', 'platform-dashboard']) void queryClient.invalidateQueries({ queryKey: [key] })
    void queryClient.invalidateQueries({ queryKey: ['platform-tenant', tenantId] })
  }

  const save = useMutation({
    mutationFn: (payload: Record<string, unknown>) => apiPatch(`/super-admin/tenants/${tenantId}`, payload),
    onSuccess: () => { refresh(); toast(t('settings.saved'), 'success') },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const setupLink = useMutation({
    mutationFn: () => apiPost<{ link?: string | null } | null>(`/super-admin/tenants/${tenantId}/owner/setup-link`),
    onSuccess: (result) => {
      setManualLink(result?.link ?? null)
      toast(result?.link ? t('account.inviteLinkReady') : t('account.setupLinkSent'), 'success')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const transfer = useMutation({
    mutationFn: (userId: string) => apiPost(`/super-admin/tenants/${tenantId}/owner`, { user_id: userId }),
    onSuccess: () => { refresh(); toast(t('settings.saved'), 'success') },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (isLoading) return <SkeletonCards count={3} />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  const tenant = data.tenant
  const Back = i18n.dir() === 'rtl' ? ArrowRight : ArrowLeft

  return (
    <div className="space-y-3" data-testid="tenant-detail">
      <div className="flex min-w-0 items-center gap-3 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]">
        <Link to="/platform/companies" className="pressable grid size-9 shrink-0 place-items-center rounded-full bg-[var(--color-chrome-fill)]" aria-label={t('platformAdmin.sections.companies')} data-testid="tenant-back">
          <Back className="size-4" aria-hidden />
        </Link>
        <span className="grid size-11 shrink-0 place-items-center rounded-full text-[1rem] font-bold text-white" style={{ background: tenant.primary_color ?? 'var(--brand)' }} aria-hidden>{initials(tenant.name)}</span>
        <div className="min-w-0 flex-1">
          <h2 className="truncate text-[1.125rem] font-bold" title={tenant.name}>{tenant.name}</h2>
          <p className="truncate text-[0.8125rem] text-[var(--color-ink-muted)]">
            <bdi dir="ltr">{tenant.slug}</bdi> · {t('superAdmin.createdOn', { date: formatDate(tenant.created_at, i18n.language) })}
          </p>
        </div>
      </div>

      <div className="grid min-w-0 items-start gap-3 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div className="min-w-0 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]">
          <SubscriptionManager tenantId={tenantId} />
        </div>

        <ul className="grid min-w-0 gap-3" data-testid="tenant-decisions">
          <StateFlowCard
            state={tenant.is_active ? 'connected' : 'paused'}
            mark={<span className="grid size-9 place-items-center rounded-full bg-[var(--color-chrome-fill)]"><Power className="size-4" aria-hidden /></span>}
            title={tenant.is_active ? t('superAdmin.suspendTitle') : t('superAdmin.activateTitle')}
            happened={{ icon: ShieldCheck, text: t(tenant.is_active ? 'common.active' : 'common.inactive'), value: tenant.users_count === null ? undefined : String(tenant.users_count) }}
            required={{ text: tenant.is_active ? t('superAdmin.suspendHint') : t('superAdmin.activateHint') }}
            foot={
              <Button size="sm" variant={tenant.is_active ? 'danger' : 'secondary'} disabled={save.isPending} onClick={() => save.mutate({ is_active: !tenant.is_active })} data-testid="tenant-toggle-active">
                {tenant.is_active ? t('superAdmin.suspend') : t('superAdmin.activate')}
              </Button>
            }
            testId="tenant-suspension"
          />
          <SupportEntry tenantId={tenantId} />
        </ul>
      </div>

      <section className="space-y-2" data-testid="tenant-people">
        <h3 className="label-caps flex items-center gap-1.5"><ShieldCheck className="size-3.5" aria-hidden />{t('superAdmin.tenantUsers')}</h3>
        {isLoading ? <Skeleton className="h-24" /> : (
          <ul className="grid min-w-0 gap-2 sm:grid-cols-2 xl:grid-cols-3">
            {data.users.map((user) => (
              <li key={user.id} className={cn('flex min-w-0 flex-col gap-2 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]', !user.is_active && 'opacity-70')} data-testid={`tenant-user-${user.id}`}>
                <div className="flex min-w-0 items-center gap-2.5">
                  <span className="grid size-9 shrink-0 place-items-center rounded-full bg-[var(--brand-soft)] text-[0.875rem] font-bold text-[var(--brand)]" aria-hidden>{initials(user.name)}</span>
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-[0.9375rem] font-semibold" title={user.name}>{user.name}</p>
                    <p className="truncate text-[0.8125rem] text-[var(--color-ink-muted)]" title={user.email}><bdi dir="ltr">{user.email}</bdi></p>
                  </div>
                  {user.is_owner && <span className="shrink-0 rounded-full bg-[var(--brand)] px-2 py-0.5 text-[0.75rem] font-bold text-[var(--brand-ink)]" data-testid="owner-badge">{t('platformAdmin.owner')}</span>}
                </div>
                <div className="flex min-w-0 flex-wrap items-center gap-1.5 text-[0.8125rem] text-[var(--color-ink-muted)]">
                  <span className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 font-semibold">{user.role ? t(`roles.${user.role}`) : '—'}</span>
                  <span>{user.last_login_at ? formatLastSeen(user.last_login_at, i18n.language) : t('superAdmin.neverLoggedIn')}</span>
                  {!user.is_active && <span className="rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 font-semibold">{t('common.inactive')}</span>}
                </div>
                <div className="mt-auto flex min-w-0 flex-wrap gap-1.5">
                  {user.role !== 'admin' && <UserModules tenantId={tenantId} userId={user.id} />}
                  {user.is_owner ? (
                    <Button size="sm" variant="ghost" icon={<UserCog className="size-4" />} onClick={() => setupLink.mutate()} loading={setupLink.isPending} data-testid="owner-setup-link">{t('account.sendSetupLink')}</Button>
                  ) : user.role === 'admin' && user.is_active ? (
                    <Button size="sm" variant="ghost" onClick={() => transfer.mutate(user.id)} data-testid={`make-owner-${user.id}`}>{t('platformAdmin.makeOwner')}</Button>
                  ) : null}
                </div>
              </li>
            ))}
          </ul>
        )}
      </section>
      <ManualLinkDialog link={manualLink} onClose={() => setManualLink(null)} />
    </div>
  )
}

/**
 * Entering a company as support: a reason, then a short-lived session inside it as its owner. The console's own
 * session is kept aside in this tab and comes back when the support session ends.
 */
function SupportEntry({ tenantId }: { tenantId: string }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [reason, setReason] = useState('')
  // A look without a hand is the default: the session reads and changes nothing until the owner chooses otherwise.
  const [readOnly, setReadOnly] = useState(true)

  const enter = useMutation({
    mutationFn: () => apiPost<{ token: string }>(`/super-admin/tenants/${tenantId}/impersonate`, { reason, read_only: readOnly }),
    onSuccess: (result) => {
      stashPlatformToken()
      tokenStorage.set(result.token)
      window.location.assign(HOME)
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <StateFlowCard
      state="idle"
      mark={<span className="grid size-9 place-items-center rounded-full bg-[var(--color-chrome-fill)]"><LifeBuoy className="size-4" aria-hidden /></span>}
      title={t('platformAdmin.enterAsSupport')}
      happened={{ text: t('platformAdmin.reason') }}
      required={{ text: t('platformAdmin.enter') }}
      foot={
        <div className="flex min-w-0 flex-1 flex-wrap items-center gap-1.5">
          <Input className="min-w-40 flex-1" aria-label={t('platformAdmin.reason')} value={reason} onChange={(e) => setReason(e.target.value)} data-testid="support-reason" />
          <button type="button" aria-pressed={readOnly} onClick={() => setReadOnly((v) => !v)} data-testid="support-readonly" className={`pressable rounded-full px-3 py-1 text-[0.8125rem] font-bold ${readOnly ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)]'}`}>{t('platformAdmin.readOnly')}</button>
          <Hint text={t('platformAdmin.enterHint')} />
          <Button size="sm" variant="secondary" disabled={reason.trim().length < 5} loading={enter.isPending} onClick={() => enter.mutate()} data-testid="support-enter">{t('platformAdmin.enter')}</Button>
        </div>
      }
      testId="support-entry"
    />
  )
}

/** One person's modules, from the console: taken away here, the API refuses them for that person. */
function UserModules({ tenantId, userId }: { tenantId: string; userId: string }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [open, setOpen] = useState(false)
  const [removing, setRemoving] = useState<string | null>(null)
  const key = ['platform-user-access', tenantId, userId]
  const { data } = useQuery({ queryKey: key, queryFn: () => apiGet<{ modules: Array<{ module: string; allowed: boolean }> }>(`/super-admin/tenants/${tenantId}/users/${userId}/access`), enabled: open })
  const change = useMutation({
    mutationFn: (body: { module: string; allowed: boolean }) => apiPatch(`/super-admin/tenants/${tenantId}/users/${userId}/access`, body),
    onSuccess: () => { setRemoving(null); void queryClient.invalidateQueries({ queryKey: key }) },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <>
      <Button size="sm" variant="ghost" onClick={() => setOpen(true)} data-testid={`user-modules-${userId}`}>{t('platformAdmin.userModules')}</Button>
      <Modal open={open} onClose={() => setOpen(false)} title={t('platformAdmin.userModules')} footer={<Button onClick={() => setOpen(false)}>{t('common.close')}</Button>}>
        <p className="mb-2 flex items-center gap-1 text-[0.875rem] text-[var(--color-ink-muted)]">{t('platformAdmin.modules')}<Hint text={t('platformAdmin.modulesHint')} /></p>
        <div className="flex flex-wrap gap-1.5">
          {(data?.modules ?? []).map((row) => (
            <button
              key={row.module}
              type="button"
              aria-pressed={row.allowed}
              onClick={() => (row.allowed ? setRemoving(row.module) : change.mutate({ module: row.module, allowed: true }))}
              data-testid={`user-module-${row.module}`}
              className={cn('pressable rounded-full px-3 py-1 text-[0.875rem] font-semibold', row.allowed ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)] line-through')}
            >
              {t(`platformAdmin.module.${row.module}`)}
            </button>
          ))}
        </div>
      </Modal>
      <Sheet
        open={removing !== null}
        onClose={() => setRemoving(null)}
        title={t('platformAdmin.accessRemoveTitle')}
        busy={change.isPending}
        doneLabel={t('platformAdmin.accessRemove')}
        onDone={() => removing && change.mutate({ module: removing, allowed: false })}
        testId="access-confirm"
        steps={[{ key: 'confirm', title: t('platformAdmin.accessRemoveTitle'), body: (
          <div className="space-y-1" data-testid="access-confirm-body">
            <p className="text-[0.9375rem] font-semibold">{removing ? t(`platformAdmin.module.${removing}`) : ''}</p>
            <p className="t-caption">{t('platformAdmin.accessRemoveBody')}</p>
          </div>
        ) }]}
      />
    </>
  )
}
