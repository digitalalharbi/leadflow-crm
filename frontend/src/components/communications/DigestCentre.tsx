import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarClock, Eye, RotateCw } from 'lucide-react'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { CompactList, CompactRow, ErrorState, MetricStrip, Skeleton } from '@/components/ui'
import { fetchDigestCentre, previewDigest, saveDigestCentre, type DigestCentreSetting, type DigestKind, type DigestPreview } from '@/features/digestCentre'
import { retryDelivery } from '@/features/emailDeliveries'
import { useApiError } from '@/hooks/useApiError'
import { cn } from '@/lib/cn'
import { formatRelative } from '@/lib/format'
import { useUi } from '@/stores/ui'

const HOURS = [6, 7, 8, 9, 10, 12, 16, 18]
const ZONES = ['Asia/Riyadh', 'Asia/Dubai', 'UTC']

/**
 * The workspace's summaries in one place: which ones are on, when and for whom, how much they say, and what became of
 * each one sent. Every choice is a chip that saves on the press; a failed send has its retry in its own row.
 * Only the admin opens it: the server refuses the rest.
 */
export function DigestCentre() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [kpisOpen, setKpisOpen] = useState(false)
  const [preview, setPreview] = useState<DigestPreview | null>(null)
  const q = useQuery({ queryKey: ['digest-centre'], queryFn: fetchDigestCentre, staleTime: 30_000 })

  const save = useMutation({
    mutationFn: saveDigestCentre,
    onSuccess: (data) => queryClient.setQueryData(['digest-centre'], data),
    onError: (e) => toast(translateError(e), 'error'),
  })
  const look = useMutation({
    mutationFn: ({ kind, draft }: { kind: DigestKind; draft: Pick<DigestCentreSetting, 'kpis' | 'project' | 'detail'> }) => previewDigest(kind, draft),
    onSuccess: setPreview,
    onError: (e) => toast(translateError(e), 'error'),
  })
  const retry = useMutation({
    mutationFn: retryDelivery,
    onSuccess: () => { toast(t('digests.retried'), 'success'); void queryClient.invalidateQueries({ queryKey: ['digest-centre'] }) },
    onError: (e) => toast(translateError(e), 'error'),
  })

  if (q.isLoading) return <Skeleton className="h-48" />
  if (q.isError || !q.data) return <ErrorState className="py-6" onRetry={() => void q.refetch()} />

  const { centre, options, counts, log, effective_timezone: zone } = q.data
  const toggle = (list: string[], key: string) => (list.includes(key) ? list.filter((k) => k !== key) : [...list, key])
  const failed = counts.failed ?? 0
  const sent = (counts.sent ?? 0) + (counts.delivered ?? 0) + (counts.logged ?? 0)

  return (
    <div className="space-y-3" data-testid="digest-centre">
      <MetricStrip
        testId="digest-metrics"
        items={[
          { key: 'sent', label: t('digests.sent'), value: sent, testId: 'digest-sent' },
          { key: 'failed', label: t('digests.failed'), value: failed, tone: failed > 0 ? 'bad' : 'neutral', testId: 'digest-failed' },
        ]}
      />

      <div className="space-y-2 rounded-[var(--radius-card)] bg-[var(--color-chrome-fill)] p-2.5" data-testid="digest-settings">
        <Group label={t('digests.kinds')}>
          {options.kinds.map((kind) => (
            <Toggle key={kind} on={centre.kinds[kind]} label={t(`digests.kind.${kind}`)} testId={`digest-kind-${kind}`}
              onClick={() => save.mutate({ kinds: { [kind]: !centre.kinds[kind] } as Partial<Record<DigestKind, boolean>> })} />
          ))}
        </Group>
        <Group label={t('digests.hour')}>
          <OptionChips label={t('digests.hour')} testId="digest-hour" value={String(centre.send_hour)} onChange={(h) => save.mutate({ send_hour: Number(h) })} options={HOURS.map((h) => ({ key: String(h), label: `${String(h).padStart(2, '0')}:00` }))} />
        </Group>
        <Group label={t('digests.zone')}>
          <OptionChips label={t('digests.zone')} testId="digest-zone" value={centre.timezone ?? ''} onChange={(z) => save.mutate({ timezone: z || null })} options={[{ key: '', label: t('digests.zoneWorkspace', { zone }) }, ...ZONES.map((z) => ({ key: z, label: z.split('/').pop() ?? z }))]} />
        </Group>
        <Group label={t('digests.roles')}>
          <Toggle on={centre.roles.length === 0} label={t('digests.everyone')} testId="digest-role-all" onClick={() => save.mutate({ roles: [] })} />
          {options.roles.slice(0, 8).map((role) => (
            <Toggle key={role} on={centre.roles.includes(role)} label={t(`roles.${role}`, { defaultValue: role })} testId={`digest-role-${role}`} onClick={() => save.mutate({ roles: toggle(centre.roles, role) })} />
          ))}
        </Group>
        <Group label={t('digests.project')}>
          <OptionChips label={t('digests.project')} testId="digest-project" value={centre.project ?? ''} onChange={(p) => save.mutate({ project: p || null })} options={[{ key: '', label: t('digests.allProjects') }, ...options.projects.map((p) => ({ key: p.id, label: p.name }))]} />
        </Group>
        <Group label={t('digests.kpis', { n: centre.kpis.length })}>
          <button type="button" onClick={() => setKpisOpen((v) => !v)} aria-expanded={kpisOpen} data-testid="digest-kpis-toggle" className="pressable min-h-7 rounded-full bg-[var(--color-surface)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--color-ink-muted)]">
            {kpisOpen ? t('digests.hideKpis') : t('digests.chooseKpis')}
          </button>
          {centre.kpis.map((key) => (
            <Toggle key={key} on label={options.kpis.find((k) => k.key === key)?.label ?? key} testId={`digest-kpi-${key}`} onClick={() => save.mutate({ kpis: toggle(centre.kpis, key) })} />
          ))}
        </Group>
        {kpisOpen && (
          <div className="flex flex-wrap gap-1" data-testid="digest-kpi-options">
            {options.kpis.filter((k) => !centre.kpis.includes(k.key)).map((k) => (
              <Toggle key={k.key} on={false} label={k.label} testId={`digest-kpi-add-${k.key}`} onClick={() => save.mutate({ kpis: [...centre.kpis, k.key] })} />
            ))}
          </div>
        )}
        <Group label={t('digests.detail')}>
          <OptionChips label={t('digests.detail')} testId="digest-detail" value={centre.detail} onChange={(d) => save.mutate({ detail: d as DigestCentreSetting['detail'] })} options={options.detail.map((d) => ({ key: d, label: t(`digests.detailOf.${d}`) }))} />
        </Group>
      </div>

      <div className="flex min-w-0 flex-wrap items-center gap-1.5" data-testid="digest-preview">
        <Eye className="size-4 text-[var(--color-ink-subtle)]" aria-hidden />
        {options.kinds.map((kind) => (
          <button key={kind} type="button" disabled={look.isPending} onClick={() => look.mutate({ kind, draft: { kpis: centre.kpis, project: centre.project, detail: centre.detail } })} data-testid={`digest-preview-${kind}`} className="pressable min-h-7 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium">
            {t(`digests.kind.${kind}`)}
          </button>
        ))}
      </div>
      {preview && (
        <CompactList testId="digest-preview-stats" label={preview.title ?? t('digests.preview')}>
          {preview.stats.map((stat) => (
            <CompactRow key={stat.label} title={stat.label} figure={<b dir="ltr" className="tabular-nums">{stat.value ?? '—'}</b>} />
          ))}
        </CompactList>
      )}

      {log.length === 0 ? (
        <p className="px-1 text-sm text-[var(--color-ink-muted)]" data-testid="digest-log-empty">{t('digests.none')}</p>
      ) : (
        <CompactList testId="digest-log" label={t('digests.log')}>
          {log.map((row) => (
            <CompactRow
              key={row.id}
              testId={`digest-row-${row.id}`}
              tone={row.status === 'failed' || row.status === 'bounced' ? 'bad' : row.status === 'queued' || row.status === 'sending' ? 'warn' : 'good'}
              mark={t(`digests.status.${row.status}`, { defaultValue: row.status })}
              icon={CalendarClock}
              title={t(`digests.kind.${row.kind}`, { defaultValue: row.kind })}
              subtitle={row.status === 'failed' ? (row.error ?? t('digests.noReason')) : row.to}
              figure={row.created_at ? <span className="text-xs text-[var(--color-ink-muted)]">{formatRelative(row.created_at, i18n.language)}</span> : undefined}
              action={row.status === 'failed' ? (
                <button type="button" onClick={() => retry.mutate(row.id)} disabled={retry.isPending} aria-label={t('common.retry')} title={t('common.retry')} data-testid={`digest-retry-${row.id}`} className="pressable grid size-8 place-items-center rounded-full bg-[var(--color-chrome-fill)]">
                  <RotateCw className="size-4" aria-hidden />
                </button>
              ) : undefined}
            />
          ))}
        </CompactList>
      )}
    </div>
  )
}

function Group({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
      <span className="shrink-0 text-[0.8125rem] font-semibold text-[var(--color-ink-muted)]">{label}</span>
      <div className="flex min-w-0 flex-wrap items-center gap-1">{children}</div>
    </div>
  )
}

function Toggle({ on, label, onClick, testId }: { on: boolean; label: string; onClick: () => void; testId: string }) {
  return (
    <button type="button" role="switch" aria-checked={on} title={label} data-testid={testId} onClick={onClick}
      className={cn('pressable min-h-7 max-w-40 truncate rounded-full px-2.5 py-0.5 text-[0.8125rem] font-medium', on ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-surface)] text-[var(--color-ink-muted)]')}>
      {label}
    </button>
  )
}
