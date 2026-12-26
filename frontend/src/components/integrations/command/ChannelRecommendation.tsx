import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, ShieldAlert, Wrench } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button } from '@/components/ui'
import type { HubChannel } from '@/features/integrationHub'
import { fetchRecommendedActions, proposeRecommendedAction, stepRecommendedAction } from '@/features/recommendedActions'
import { useApiError } from '@/hooks/useApiError'
import { hasPermission } from '@/lib/permissions'
import { useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'

/**
 * The one step the server recommends for a channel that is not well: what, why, and the approval. Approving records the
 * decision (a refused connection is sensitive and the server lets only an admin or a manager approve it); the work itself is the
 * channel's own button. Nothing here connects, sends or retries by itself.
 */
export function ChannelRecommendation({ channel }: { channel: HubChannel }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const user = useAuth((s) => s.user)
  const rec = channel.recommended
  // The server lets only whoever may edit integrations propose or approve a channel step, so only they see the button.
  const allowed = rec != null && hasPermission(user, 'integrations.edit')
  const list = useQuery({ queryKey: ['recommended-actions'], queryFn: fetchRecommendedActions, enabled: allowed })
  const existing = (list.data?.actions ?? []).find((a) => a.signal_ref === channel.key && a.action === rec?.action && (a.status === 'proposed' || a.status === 'approved'))

  const approve = useMutation({
    mutationFn: async () => {
      if (!rec) return null
      const base = existing ?? (await proposeRecommendedAction({ signal_kind: 'recommendation', signal_ref: channel.key, reason: t(`icmd.rec.reason.${rec.reason}`, { defaultValue: rec.reason }), action: rec.action, owner_role: rec.owner_role })).action

      return base.status === 'proposed' ? stepRecommendedAction(base.id, 'approve') : null
    },
    onSuccess: () => { void queryClient.invalidateQueries({ queryKey: ['recommended-actions'] }) },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (!rec || !allowed) return null

  const approved = existing?.status === 'approved'

  return (
    <div className="flex flex-wrap items-center gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-muted)] p-3 text-[0.875rem]" data-testid="channel-recommendation">
      {rec.sensitive ? <ShieldAlert size={16} className="shrink-0" aria-hidden /> : <Wrench size={16} className="shrink-0" aria-hidden />}
      <span className="font-semibold" data-testid="rec-action">{t(`icmd.rec.action.${rec.action}`, { defaultValue: rec.action })}</span>
      <span className="text-[var(--color-ink-muted)]" data-testid="rec-reason">{t(`icmd.rec.reason.${rec.reason}`, { defaultValue: rec.reason })}</span>
      {rec.sensitive && <span className="rounded-full border border-current/20 px-2 py-0.5" data-testid="rec-sensitive">{t('icmd.rec.sensitive')}</span>}
      {approved
        ? <span className="inline-flex items-center gap-1 text-[var(--color-success)]" data-testid="rec-approved"><Check size={14} aria-hidden />{t('icmd.rec.approved')}</span>
        : <Button size="sm" loading={approve.isPending} onClick={() => approve.mutate()} data-testid="rec-approve">{t('icmd.rec.approve')}</Button>}
    </div>
  )
}
