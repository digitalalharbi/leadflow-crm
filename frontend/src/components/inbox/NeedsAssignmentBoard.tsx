import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CircleHelp, MessageCircle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Hint } from '@/components/boards/Hint'
import { fetchWaitingMessages, placeWaitingMessage } from '@/features/inbox'
import { useApiError } from '@/hooks/useApiError'
import { can, useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'

/**
 * WhatsApp replies that fit more than one of a person's opportunities with nothing saying which. Each is a card: what the
 * customer wrote, then one button per opportunity it could belong to. Pressing one places the message there, once.
 *
 * Shown only to people who may place it, and only when something is waiting: an empty board is not drawn.
 */
export function NeedsAssignmentBoard() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const translateError = useApiError()
  const toast = useUi((s) => s.toast)
  const user = useAuth((s) => s.user)
  const allowed = can.seeAllLeads(user)

  const { data } = useQuery({ queryKey: ['inbox-needs-assignment'], queryFn: fetchWaitingMessages, enabled: allowed, refetchInterval: 60_000 })
  const place = useMutation({
    mutationFn: ({ id, leadId }: { id: string; leadId: string }) => placeWaitingMessage(id, leadId),
    onSuccess: () => {
      toast(t('inbox.needs.placed'), 'success')
      void queryClient.invalidateQueries({ queryKey: ['inbox-needs-assignment'] })
      void queryClient.invalidateQueries({ queryKey: ['inbox'] })
    },
    onError: (error) => toast(translateError(error), 'error'),
  })

  if (!allowed || !data || data.items.length === 0) return null

  return (
    <section className="mb-4 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]" data-testid="needs-assignment">
      <h3 className="mb-2 flex items-center gap-1.5 font-extrabold">
        <CircleHelp className="size-4 text-[var(--color-warning)]" aria-hidden />
        {t('inbox.needs.title')}
        <span className="tabular rounded-full bg-[var(--color-surface-muted)] px-2 text-[0.75rem]" data-testid="needs-assignment-count">{data.count}</span>
        <Hint text={t('inbox.needs.tip')} />
      </h3>
      <ul className="grid grid-cols-1 gap-2 md:grid-cols-2 xl:grid-cols-3">
        {data.items.map((item) => (
          <li key={item.id} className="flex min-w-0 flex-col gap-2 rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] p-2.5" data-testid="needs-assignment-card">
            <div className="flex items-start gap-2">
              <MessageCircle className="mt-0.5 size-4 shrink-0 text-[var(--color-ink-subtle)]" aria-hidden />
              <p className="line-clamp-3 min-w-0 flex-1 text-[0.9375rem]" title={item.text ?? ''}>{item.text ?? '—'}</p>
            </div>
            {item.received_at && (
              <span className="tabular text-[0.75rem] text-[var(--color-ink-subtle)]" dir="ltr">{new Date(item.received_at).toLocaleString(i18n.language)}</span>
            )}
            <div className="flex flex-wrap gap-1.5">
              {item.opportunities.map((o) => (
                <button
                  key={o.id}
                  type="button"
                  className="pressable max-w-full truncate rounded-full bg-[var(--brand)] px-3 py-1.5 text-[0.8125rem] font-medium text-[var(--brand-ink)] disabled:opacity-60"
                  disabled={place.isPending}
                  title={[o.name, o.project, o.owner].filter(Boolean).join(' · ')}
                  onClick={() => place.mutate({ id: item.id, leadId: o.id })}
                  data-testid="needs-assignment-pick"
                >
                  {o.project ?? o.name}
                </button>
              ))}
            </div>
          </li>
        ))}
      </ul>
    </section>
  )
}
