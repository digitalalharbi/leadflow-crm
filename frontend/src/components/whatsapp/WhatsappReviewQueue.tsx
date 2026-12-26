import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { Badge, Button, Modal, Skeleton } from '@/components/ui'
import { LoadFailedStrip } from '@/components/messaging/LoadFailedStrip'
import { OptionChips } from '@/components/boards/FilterChips'
import { fetchWhatsappReviews, resolveWhatsappReview } from '@/features/conversations'
import { formatRelative } from '@/lib/format'
import { ApiError } from '@/lib/api'
import type { WhatsappReview } from '@/types/api'
import { NoAccessNote } from './NoAccessNote'

const KEY = ['whatsapp-reviews'] as const

/** How many messages wait for a person; null while unknown or when the server does not let this person see them. */
export function useReviewCount(): number | null {
  const q = useQuery({ queryKey: KEY, queryFn: fetchWhatsappReviews, retry: false })
  return q.data ? q.data.reviews.length : null
}

/**
 * Messages the provider may or may not have accepted. They are never sent again by themselves: a person checks the
 * provider's own record and says whether it left, and only "it did not" lets it go again. Resolving asks twice: a
 * choice, then a confirmation.
 */
export function WhatsappReviewQueue() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [open, setOpen] = useState<WhatsappReview | null>(null)
  const [sent, setSent] = useState<'' | 'sent' | 'not'>('')

  const q = useQuery({ queryKey: KEY, queryFn: fetchWhatsappReviews, retry: false })

  const resolve = useMutation({
    mutationFn: () => resolveWhatsappReview((open as WhatsappReview).uuid, sent === 'sent'),
    onSuccess: () => {
      setOpen(null)
      setSent('')
      void queryClient.invalidateQueries({ queryKey: KEY })
      toast(t('whatsapp.review.resolved'), 'success')
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  if (q.error instanceof ApiError && q.error.status === 403) return <NoAccessNote what={t('whatsapp.review.title')} testId="wa-review-no-access" />
  if (q.isLoading) return <Skeleton className="h-16" />
  if (q.isError) return <LoadFailedStrip testId="wa-review-failed" message={t('whatsapp.review.loadFailed')} onRetry={() => void q.refetch()} />

  const rows = q.data?.reviews ?? []
  const close = () => { setOpen(null); setSent('') }

  return (
    <section className="min-w-0 space-y-3 rounded-[var(--radius-card)] border border-[var(--color-line)] p-3" data-testid="wa-reviews">
      <header className="flex min-w-0 items-center gap-2">
        <AlertTriangle className="size-4 shrink-0 text-[var(--color-ink-muted)]" aria-hidden />
        <h3 className="min-w-0 flex-1 truncate text-[0.9375rem] font-medium">{t('whatsapp.review.title')}</h3>
        <Badge tone={rows.length ? 'warning' : 'neutral'} testId="wa-review-count">{rows.length}</Badge>
      </header>

      {rows.length === 0 ? (
        <p className="text-sm text-[var(--color-ink-muted)]" data-testid="wa-review-empty">{t('whatsapp.review.empty')}</p>
      ) : (
        <ul className="space-y-2">
          {rows.map((r) => (
            <li key={r.uuid} className="flex min-w-0 flex-wrap items-center gap-2" data-testid="wa-review-row">
              <span className="min-w-0 flex-1 basis-40">
                <span className="block truncate font-medium" title={r.template_name ?? r.reference ?? ''} dir="ltr">{r.template_name ?? r.reference ?? '—'}</span>
                <span className="block truncate text-[0.8125rem] text-[var(--color-ink-muted)]">
                  {t(`whatsapp.review.reason_${r.reason}`, { defaultValue: r.reason })}
                  {r.since ? ` · ${t('whatsapp.review.since', { when: formatRelative(r.since, i18n.language) })}` : ''}
                </span>
              </span>
              <Button size="sm" variant="secondary" onClick={() => setOpen(r)} data-testid="wa-review-resolve">{t('whatsapp.review.resolve')}</Button>
            </li>
          ))}
        </ul>
      )}

      <Modal
        open={Boolean(open)}
        onClose={close}
        title={t('whatsapp.review.confirmTitle')}
        description={t('whatsapp.review.confirmBody')}
        footer={
          <>
            <Button variant="ghost" onClick={close}>{t('common.cancel')}</Button>
            <Button onClick={() => resolve.mutate()} loading={resolve.isPending} disabled={!sent} data-testid="wa-review-confirm">{t('whatsapp.review.confirm')}</Button>
          </>
        }
      >
        <OptionChips
          label={t('whatsapp.review.confirmTitle')}
          testId="wa-review-choice"
          value={sent}
          options={[{ key: 'sent', label: t('whatsapp.review.sent') }, { key: 'not', label: t('whatsapp.review.notSent') }]}
          onChange={(k) => setSent(k as 'sent' | 'not')}
        />
      </Modal>
    </section>
  )
}
