import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, Trash2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody, CardHeader, Input, Skeleton } from '@/components/ui'
import { addCostEntry, fetchCostEntries, removeCostEntry } from '@/features/realEstate'
import { useApiError } from '@/hooks/useApiError'
import { formatCurrency, formatDate } from '@/lib/format'
import { useUi } from '@/stores/ui'

const today = () => new Date().toISOString().slice(0, 10)

/**
 * The costs a person confirmed for one project (an event, a photographer, a broker's fee). The owner's real-estate
 * report divides exactly these by the customers who reached each step; nothing here is estimated, and a project with no
 * entries reports a dash, not a zero.
 */
export function CostEntriesPanel({ projectId }: { projectId: string }) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [amount, setAmount] = useState('')
  const [label, setLabel] = useState('')
  const [date, setDate] = useState(today)
  const { data, isLoading } = useQuery({ queryKey: ['cost-entries', projectId], queryFn: () => fetchCostEntries(projectId), retry: false })

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['cost-entries', projectId] })
    void queryClient.invalidateQueries({ queryKey: ['real-estate-report'] })
  }
  const add = useMutation({
    mutationFn: () => addCostEntry(projectId, { amount: Number(amount), occurred_on: date, label: label.trim() || undefined }),
    onSuccess: () => { setAmount(''); setLabel(''); toast(t('costEntries.saved'), 'success'); refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const remove = useMutation({
    mutationFn: (id: string) => removeCostEntry(projectId, id),
    onSuccess: () => { toast(t('costEntries.removed'), 'success'); refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <Card data-testid="cost-entries">
      <CardHeader title={t('costEntries.title')} />
      <CardBody className="space-y-2">
        <div className="grid grid-cols-2 gap-2">
          <Input type="number" inputMode="decimal" min={1} dir="ltr" label={t('costEntries.amount')} value={amount} onChange={(e) => setAmount(e.target.value)} data-testid="cost-amount" />
          <Input type="date" dir="ltr" max={today()} label={t('costEntries.date')} value={date} onChange={(e) => setDate(e.target.value)} data-testid="cost-date" />
          <div className="col-span-2"><Input label={t('costEntries.label')} maxLength={120} value={label} onChange={(e) => setLabel(e.target.value)} data-testid="cost-label" /></div>
        </div>
        <Button size="sm" icon={<Plus className="size-4" aria-hidden />} disabled={!(Number(amount) > 0) || !date} loading={add.isPending} onClick={() => add.mutate()} data-testid="cost-add">{t('costEntries.add')}</Button>

        {isLoading ? <Skeleton className="h-10" /> : (data?.length ?? 0) === 0 ? <p className="t-caption" data-testid="cost-empty">—</p> : (
          <ul className="space-y-1" data-testid="cost-list">
            {data?.map((e) => (
              <li key={e.id} className="flex min-w-0 items-center gap-2 text-[0.9375rem]" data-testid="cost-row">
                <span className="min-w-0 flex-1 truncate" title={e.label ?? undefined}>{e.label ?? '—'}</span>
                <span className="t-caption tabular-nums" dir="ltr">{formatDate(e.occurred_on, i18n.language)}</span>
                <span className="tabular-nums font-semibold">{formatCurrency(e.amount, 'SAR', i18n.language)}</span>
                <Button size="icon" variant="ghost" aria-label={t('costEntries.remove')} title={t('costEntries.remove')} icon={<Trash2 className="size-4" aria-hidden />} onClick={() => remove.mutate(e.id)} />
              </li>
            ))}
          </ul>
        )}
      </CardBody>
    </Card>
  )
}
