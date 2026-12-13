import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { RefreshCw } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Input, Skeleton } from '@/components/ui'
import { LEADS_BY_APPROVAL, chooseAdAccounts, fetchAdAccounts, leadsFromAccount, syncAdConnection } from '@/features/adConnections'
import type { AdPlatformKey } from '@/features/campaigns'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

/** The accounts a connection reaches: tick the ones to read, and read them now. */
export function AdAccountsChoice({ platform }: { platform: AdPlatformKey }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const [ticked, setTicked] = useState<Set<string> | null>(null)
  const { data, isLoading, isError } = useQuery({ queryKey: ['ad-accounts', platform], queryFn: () => fetchAdAccounts(platform), retry: false })
  const accounts = data?.accounts ?? []
  const chosen = ticked ?? new Set(accounts.filter((a) => a.selected).map((a) => a.id))

  const sync = useMutation({
    mutationFn: async () => {
      // Every box ticked is kept as "all", so an account added later is read too.
      if (ticked) await chooseAdAccounts(platform, ticked.size === accounts.length ? [] : [...ticked])

      return syncAdConnection(platform)
    },
    onSuccess: (result) => {
      setTicked(null)
      toast(t('adConnections.updatedNow', { accounts: result.accounts, campaigns: result.campaigns }), 'success')
      void queryClient.invalidateQueries({ queryKey: ['ad-accounts', platform] })
      void queryClient.invalidateQueries({ queryKey: ['ad-connection', platform] })
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  const [pageId, setPageId] = useState('')
  const leads = useMutation({
    mutationFn: (accountId: string) => leadsFromAccount(platform, { account_id: accountId, page_id: pageId || undefined }),
    onSuccess: () => {
      toast(t('adConnections.pullingLeads'), 'success')
      void queryClient.invalidateQueries({ queryKey: ['integration-health'] })
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  if (isLoading) return <Skeleton className="h-16" />
  // The platform's refusal is not a mistake in the form: say what to do about it.
  if (isError) return <p className="notice notice-danger" data-testid="ad-accounts-error">{t('adConnections.accountsFailed')}</p>

  const toggle = (id: string) => {
    const next = new Set(chosen)
    if (!next.delete(id)) next.add(id)
    setTicked(next)
  }

  return (
    <div className="space-y-2" data-testid="ad-accounts">
      <p className="t-label">{t('adConnections.accounts')}</p>
      {accounts.length === 0 && <p className="t-caption">{t('adConnections.noAccounts')}</p>}
      <ul className="max-h-48 space-y-1 overflow-y-auto">
        {accounts.map((account) => (
          <li key={account.id}>
            <label className="flex min-h-11 items-center gap-2 text-sm">
              <input type="checkbox" checked={chosen.has(account.id)} onChange={() => toggle(account.id)} className="size-4 accent-[var(--brand)]" />
              <span className="min-w-0 flex-1 truncate">{account.name ?? account.id}</span>
              <span className="text-[var(--color-ink-subtle)]" dir="ltr">{account.currency}</span>
            </label>
          </li>
        ))}
      </ul>
      {accounts.length > 0 && LEADS_BY_APPROVAL.includes(platform) && (
        <div className="space-y-2 border-t border-[var(--color-line)] pt-2" data-testid="ad-leads">
          {platform === 'tiktok' && <Input label={t('adConnections.pageId')} dir="ltr" inputMode="numeric" value={pageId} onChange={(e) => setPageId(e.target.value)} />}
          <Button
            size="sm"
            variant="outline"
            loading={leads.isPending}
            disabled={chosen.size !== 1 || (platform === 'tiktok' && !/^\d+$/.test(pageId))}
            onClick={() => leads.mutate([...chosen][0])}
          >
            {t('adConnections.pullLeads')}
          </Button>
          {chosen.size !== 1 && <p className="t-caption">{t('adConnections.pullLeadsOne')}</p>}
        </div>
      )}
      {accounts.length > 0 && (
        <Button variant="outline" size="sm" icon={<RefreshCw className="size-4" />} loading={sync.isPending} disabled={chosen.size === 0} onClick={() => sync.mutate()} data-testid="ad-sync-now">
          {t('adConnections.syncNow')}
        </Button>
      )}
    </div>
  )
}
