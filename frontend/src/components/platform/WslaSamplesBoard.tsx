import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { FlaskConical, Trash2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Card, CardBody, Skeleton } from '@/components/ui'
import { Hint } from '@/components/boards'
import { apiDelete, apiGet } from '@/lib/api'
import { formatLastSeen } from '@/lib/format'

interface Capture {
  received_at: string | null
  workspace: string | null
  integration: string | null
  outcome: string
  detail: { header_names?: string[]; events?: number } | null
  sample: unknown
}

interface WslaSamples { parsers_registered: boolean; retention_hours: number; waiting_for_assignment: number; captures: Capture[] }

/**
 * What WSLA's webhook sent, scrubbed, for the platform owner only. Says plainly whether a parser exists: while none does, every
 * delivery is "quarantined" and touches nothing. A sample is shape only (no names, numbers, text or tokens).
 */
export function WslaSamplesBoard() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const [open, setOpen] = useState<number | null>(null)

  const { data, isLoading } = useQuery({ queryKey: ['platform-wsla-samples'], queryFn: () => apiGet<WslaSamples>('/super-admin/wsla/captures'), refetchInterval: 60_000 })
  const purge = useMutation({
    mutationFn: () => apiDelete('/super-admin/wsla/captures'),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['platform-wsla-samples'] }),
  })

  if (isLoading || !data) return <Skeleton className="mt-4 h-28" />

  return (
    <Card className="mt-4" data-testid="wsla-samples">
      <CardBody>
        <h3 className="mb-2 flex flex-wrap items-center gap-2 font-extrabold">
          <FlaskConical className="size-4" aria-hidden />
          {t('platformAdmin.wsla.title')}
          <Hint text={t('platformAdmin.wsla.tip')} />
          <span className="rounded-full bg-[var(--color-surface-muted)] px-2 py-0.5 text-[0.75rem] font-bold" data-testid="wsla-parser" data-registered={data.parsers_registered}>
            {t('platformAdmin.wsla.parser')}: {t(data.parsers_registered ? 'platformAdmin.wsla.hasParser' : 'platformAdmin.wsla.noParser')}
          </span>
          <span className="rounded-full bg-[var(--color-surface-muted)] px-2 py-0.5 text-[0.75rem]">{t('platformAdmin.wsla.keep', { hours: data.retention_hours })}</span>
          <span className="rounded-full bg-[var(--color-surface-muted)] px-2 py-0.5 text-[0.75rem] tabular">{t('platformAdmin.wsla.waiting')}: {data.waiting_for_assignment}</span>
          <Button size="sm" variant="ghost" className="ms-auto" icon={<Trash2 className="size-4" />} loading={purge.isPending} onClick={() => purge.mutate()} disabled={data.captures.length === 0} data-testid="wsla-purge">
            {t('platformAdmin.wsla.purge')}
          </Button>
        </h3>
        {data.captures.length === 0 ? (
          <p className="text-sm text-[var(--color-ink-muted)]" data-testid="wsla-empty">{t('platformAdmin.wsla.empty')}</p>
        ) : (
          <ul className="space-y-1.5">
            {data.captures.map((c, i) => (
              <li key={`${c.received_at}-${i}`} className="rounded-[var(--radius-control)] bg-[var(--color-surface-muted)] px-2.5 py-1.5">
                <button type="button" className="pressable flex w-full flex-wrap items-center gap-2 text-start text-[0.875rem]" onClick={() => setOpen(open === i ? null : i)} data-testid="wsla-capture">
                  <span className="font-semibold">{c.workspace ?? '—'}</span>
                  <span className="rounded-full bg-[var(--color-surface)] px-2 text-[0.75rem] font-bold">{t(`platformAdmin.wsla.${c.outcome}`, { defaultValue: c.outcome })}</span>
                  <span className="tabular ms-auto text-[0.75rem] text-[var(--color-ink-subtle)]">{formatLastSeen(c.received_at, i18n.language)}</span>
                </button>
                {open === i && (
                  <pre dir="ltr" className="mt-1.5 max-h-64 overflow-auto whitespace-pre-wrap break-all rounded-[var(--radius-control)] bg-[var(--color-surface)] p-2 text-xs">{JSON.stringify(c.sample, null, 2)}</pre>
                )}
              </li>
            ))}
          </ul>
        )}
      </CardBody>
    </Card>
  )
}
