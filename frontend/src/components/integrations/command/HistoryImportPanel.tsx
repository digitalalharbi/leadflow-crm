import { useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { Check, Eye, Undo2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button } from '@/components/ui'
import { useApiError } from '@/hooks/useApiError'
import { apiGet, apiPost } from '@/lib/api'
import { useUi } from '@/stores/ui'

export interface HistoryReport {
  rows: number; valid: number; refused: number; unique_customers: number; already_known: number; new_customers: number; repeat_registrations: number
  refused_by_reason: Record<string, number>; first_at: string | null; last_at: string | null
}

/** Whether this person is offered the history import at all: an admin of a workspace the platform owner named. False until the server says so. */
export function useHistoryImportEnabled(open: boolean) {
  return useQuery({
    queryKey: ['history-import-status'],
    queryFn: () => apiGet<{ enabled: boolean }>('/imports/history/status').then((r) => r.enabled),
    enabled: open,
    staleTime: 60_000,
  }).data === true
}

function Stat({ label, value, testId }: { label: string; value: number; testId: string }) {
  return (
    <div className="min-w-0 rounded-lg bg-[var(--color-chrome-fill)] px-2 py-1.5 text-center" data-testid={testId}>
      <p className="tabular-nums text-[1.0625rem] font-semibold">{value}</p>
      <p className="truncate text-[0.75rem] text-[var(--color-ink-muted)]" title={label}>{label}</p>
    </div>
  )
}

/**
 * Preview, approve, roll back. The preview writes nothing; filing starts only after a person approves it; a filed import
 * can be rolled back once, with a second named step to confirm.
 */
export function HistoryImportPanel({ importId, mapping }: { importId: string; mapping: Record<string, string> }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [report, setReport] = useState<HistoryReport | null>(null)
  const [approved, setApproved] = useState(false)
  const [confirming, setConfirming] = useState(false)
  const [rolledBack, setRolledBack] = useState<number | null>(null)
  const targets = Object.values(mapping)
  const ready = targets.includes('phone') && targets.includes('received_at')
  const base = `/imports/${importId}/history`

  const preview = useMutation({
    mutationFn: () => apiPost<{ report: HistoryReport }>(`${base}/dry-run`, { mapping }),
    onSuccess: (r) => { setReport(r.report); setApproved(false) },
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const approve = useMutation({
    mutationFn: () => apiPost(`${base}/approve`, {}),
    onSuccess: () => { setApproved(true); toast(t('historyImport.started'), 'success') },
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const rollback = useMutation({
    mutationFn: () => apiPost<{ rolled_back_leads: number }>(`${base}/rollback`, {}),
    onSuccess: (r) => { setRolledBack(r.rolled_back_leads); setConfirming(false) },
    onError: (caught) => { setConfirming(false); toast(translateError(caught), 'error') },
  })

  return (
    <div className="space-y-3" data-testid="history-import">
      <div className="flex flex-wrap items-center gap-2">
        <Button size="sm" variant="outline" disabled={!ready} loading={preview.isPending} onClick={() => preview.mutate()} icon={<Eye className="size-3.5" />} data-testid="history-preview"
          title={ready ? undefined : t('historyImport.needDate')}>{t('historyImport.preview')}</Button>
        {report && !approved && rolledBack === null && (
          <Button size="sm" loading={approve.isPending} disabled={report.valid === 0} onClick={() => approve.mutate()} icon={<Check className="size-3.5" />} data-testid="history-approve">{t('historyImport.approve')}</Button>
        )}
        {approved && rolledBack === null && (confirming ? (
          <Button size="sm" variant="danger" loading={rollback.isPending} onClick={() => rollback.mutate()} icon={<Undo2 className="size-3.5" />} data-testid="history-rollback-confirm">{t('historyImport.confirmRollback')}</Button>
        ) : (
          <Button size="sm" variant="outline" onClick={() => setConfirming(true)} icon={<Undo2 className="size-3.5" />} data-testid="history-rollback">{t('historyImport.rollback')}</Button>
        ))}
        {rolledBack !== null && <span className="text-[0.875rem]" data-testid="history-rolled-back">{t('historyImport.rolledBack', { n: rolledBack })}</span>}
      </div>
      {report && (
        <>
          <div className="grid grid-cols-3 gap-1.5 min-[480px]:grid-cols-6">
            <Stat label={t('historyImport.rows')} value={report.rows} testId="history-rows" />
            <Stat label={t('historyImport.valid')} value={report.valid} testId="history-valid" />
            <Stat label={t('historyImport.refused')} value={report.refused} testId="history-refused" />
            <Stat label={t('historyImport.customers')} value={report.unique_customers} testId="history-customers" />
            <Stat label={t('historyImport.known')} value={report.already_known} testId="history-known" />
            <Stat label={t('historyImport.repeats')} value={report.repeat_registrations} testId="history-repeats" />
          </div>
          {Object.keys(report.refused_by_reason).length > 0 && (
            <div className="flex flex-wrap gap-1">
              {Object.entries(report.refused_by_reason).map(([reason, n]) => (
                <span key={reason} className="rounded-full bg-[color-mix(in_srgb,var(--color-warning)_14%,transparent)] px-2 py-0.5 text-[0.75rem] text-[var(--color-warning)]">{t(`historyImport.reason.${reason}`, { defaultValue: reason })} {n}</span>
              ))}
            </div>
          )}
        </>
      )}
    </div>
  )
}
