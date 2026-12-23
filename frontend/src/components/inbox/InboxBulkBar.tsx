import { useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { AlarmClock, Archive, CheckCheck, UserRound, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { Button } from '@/components/ui'
import { bulkInbox, type BulkAction, type BulkResult } from '@/features/inbox'
import { fetchAssignableUsers } from '@/features/leads'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

const SNOOZE = ['hour', 'tomorrow', 'week'] as const

function snoozeUntil(kind: (typeof SNOOZE)[number]): string {
  const at = new Date()
  if (kind === 'hour') at.setHours(at.getHours() + 1)
  else { at.setDate(at.getDate() + (kind === 'tomorrow' ? 1 : 7)); at.setHours(9, 0, 0, 0) }
  return at.toISOString()
}

/**
 * What can be done to the conversations that are ticked: read, put aside, close, hand to someone. Every one goes
 * through the same server rule as the single action, and what the server declined is said with its count.
 */
export function InboxBulkBar({ ids, canAssign, onDone, onClear }: {
  ids: string[]
  canAssign: boolean
  onDone: () => void
  onClear: () => void
}) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [panel, setPanel] = useState<'snooze' | 'assign' | null>(null)
  const users = useQuery({ queryKey: ['assignable-users'], queryFn: fetchAssignableUsers, staleTime: 5 * 60_000, enabled: canAssign && panel === 'assign' })

  const run = useMutation({
    mutationFn: (body: { action: BulkAction; until?: string; assigned_to?: string | null }) => bulkInbox({ ...body, ids }),
    onSuccess: (result: BulkResult) => {
      setPanel(null)
      toast(result.skipped.length > 0 ? t('inbox.bulk.partial', { done: result.done, skipped: result.skipped.length }) : t('inbox.bulk.done', { count: result.done }), result.skipped.length > 0 ? 'info' : 'success')
      onDone()
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  const chip = 'pressable inline-flex items-center gap-1 rounded-full bg-[var(--color-surface)] px-3 py-1 text-[0.8125rem] font-medium text-[var(--color-ink)] hover:bg-[var(--color-line)] disabled:opacity-50'

  return (
    <div className="sticky bottom-3 z-10 mt-3 rounded-[var(--radius-card)] bg-[var(--color-ink)] p-2 text-[var(--color-surface)] shadow-lg" data-testid="inbox-bulk-bar">
      <div className="flex flex-wrap items-center gap-1.5">
        <span className="tabular px-2 text-[0.875rem] font-semibold" data-testid="inbox-bulk-count">{t('inbox.bulk.selected', { count: ids.length })}</span>
        <button type="button" className={chip} disabled={run.isPending} onClick={() => run.mutate({ action: 'read' })} data-testid="inbox-bulk-read"><CheckCheck className="size-4" aria-hidden />{t('inbox.markRead')}</button>
        <button type="button" className={chip} disabled={run.isPending} onClick={() => setPanel(panel === 'snooze' ? null : 'snooze')} aria-expanded={panel === 'snooze'} data-testid="inbox-bulk-snooze"><AlarmClock className="size-4" aria-hidden />{t('inbox.snooze')}</button>
        <button type="button" className={chip} disabled={run.isPending} onClick={() => run.mutate({ action: 'close' })} data-testid="inbox-bulk-close"><Archive className="size-4" aria-hidden />{t('inbox.close')}</button>
        {canAssign && (
          <button type="button" className={chip} disabled={run.isPending} onClick={() => setPanel(panel === 'assign' ? null : 'assign')} aria-expanded={panel === 'assign'} data-testid="inbox-bulk-assign"><UserRound className="size-4" aria-hidden />{t('inbox.reassign')}</button>
        )}
        <Button size="sm" variant="ghost" className="ms-auto !text-[var(--color-surface)]" onClick={onClear} aria-label={t('inbox.bulk.clear')} data-testid="inbox-bulk-clear"><X className="size-4" /></Button>
      </div>

      {panel === 'snooze' && (
        <div className="mt-2 rounded-[var(--radius-control)] bg-[var(--color-surface)] p-2 text-[var(--color-ink)]">
          <OptionChips
            label={t('inbox.snooze')}
            testId="inbox-bulk-until"
            value="none"
            onChange={(kind) => run.mutate({ action: 'snooze', until: snoozeUntil(kind as (typeof SNOOZE)[number]) })}
            options={SNOOZE.map((kind) => ({ key: kind, label: t(`inbox.snooze_${kind}`) }))}
          />
        </div>
      )}

      {panel === 'assign' && (
        <div className="mt-2 rounded-[var(--radius-control)] bg-[var(--color-surface)] p-2 text-[var(--color-ink)]">
          <OptionChips
            label={t('inbox.reassign')}
            testId="inbox-bulk-owner"
            value="none"
            onChange={(to) => run.mutate({ action: 'assign', assigned_to: to === '' ? null : to })}
            options={[{ key: '', label: t('inbox.who_unassigned') }, ...(users.data ?? []).map((u) => ({ key: u.id, label: u.name }))]}
          />
        </div>
      )}
    </div>
  )
}
