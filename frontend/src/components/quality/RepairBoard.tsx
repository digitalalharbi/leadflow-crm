import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, ArrowLeft, CheckCircle2, Copy, GitMerge, Link2, Loader2, MailWarning, Undo2, UserRound, Wrench, Hash } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, ErrorState } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { Hint } from '@/components/boards/Hint'
import {
  applyRepairs,
  fetchAppliedRepairs,
  fetchRepairPreview,
  fetchRepairSummary,
  repairKinds,
  undoDaysLeft,
  undoRepair,
  type AppliedRepair,
  type RepairChange,
  type RepairKind,
  type RepairProposal,
} from '@/features/dataRepairs'
import { useApiError } from '@/hooks/useApiError'
import { formatNumber } from '@/lib/format'
import { cn } from '@/lib/cn'
import { useUi } from '@/stores/ui'

const ICONS: Record<RepairKind, typeof Link2> = {
  attribution: Link2,
  duplicates: Copy,
  stuck_state: UserRound,
  stuck_messages: MailWarning,
  counts: Hash,
}

/** Whether a repair key opens a lead (the message kind's keys point at a message, not a lead). */
const isLeadKey = (key: string) => !/^[em]:/.test(key)

/**
 * One board for every historical problem: a card per type with what was found, a preview of the exact rows with the
 * value now and the value after, and chips that apply or undo. Nothing is written until a person presses apply; each
 * applied repair keeps its previous values and can be put back for thirty days.
 */
export function RepairBoard() {
  const { t, i18n } = useTranslation()
  const translateError = useApiError()
  const toast = useUi((s) => s.toast)
  const queryClient = useQueryClient()
  const [kind, setKind] = useState<RepairKind>('attribution')
  const [tab, setTab] = useState<'proposals' | 'applied'>('proposals')

  const summary = useQuery({ queryKey: ['repairs', 'summary'], queryFn: fetchRepairSummary })
  const applied = useQuery({ queryKey: ['repairs', 'applied'], queryFn: fetchAppliedRepairs })
  const canApply = summary.data?.can_apply ?? false

  // Open on the first card that has something to do.
  const [chosen, setChosen] = useState(false)
  useEffect(() => {
    if (chosen || !summary.data) return
    const first = summary.data.kinds.find((k) => k.fixable + k.needs_person > 0)
    if (first) setKind(first.kind)
  }, [summary.data, chosen])

  const refresh = () => void queryClient.invalidateQueries({ queryKey: ['repairs'] })

  if (summary.isError) {
    return <ErrorState message={translateError(summary.error)} onRetry={() => void summary.refetch()} />
  }

  const live = (applied.data ?? []).filter((r) => r.status === 'applied')

  return (
    <Card data-testid="repair-board">
      <CardBody className="space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h2 className="t-h3 flex items-center gap-2">
            <Wrench className="size-4" aria-hidden />
            {t('dataQuality.repairs.title')}
            <Hint text={t('dataQuality.repairs.hint', { days: summary.data?.undo_days ?? 30 })} />
          </h2>
          <OptionChips
            label={t('dataQuality.repairs.view')}
            testId="repair-tab"
            value={tab}
            onChange={(k) => setTab(k as 'proposals' | 'applied')}
            options={[
              { key: 'proposals', label: t('dataQuality.repairs.tabs.proposals') },
              { key: 'applied', label: `${t('dataQuality.repairs.tabs.applied')} ${live.length ? formatNumber(live.length, i18n.language) : ''}`.trim() },
            ]}
          />
        </div>

        <div className="grid grid-cols-2 gap-2 lg:grid-cols-5" data-testid="repair-kinds">
          {repairKinds.map((k, index) => {
            const row = summary.data?.kinds.find((s) => s.kind === k)
            const Icon = ICONS[k]
            const total = (row?.fixable ?? 0) + (row?.needs_person ?? 0)
            const selected = kind === k && tab === 'proposals'

            return (
              <button
                key={k}
                type="button"
                data-testid={`repair-kind-${k}`}
                aria-pressed={selected}
                onClick={() => {
                  setChosen(true)
                  setKind(k)
                  setTab('proposals')
                }}
                className={cn(
                  'pressable min-w-0 rounded-[var(--radius-card)] border p-2.5 text-start transition-colors',
                  repairKinds.length % 2 === 1 && index === repairKinds.length - 1 && 'col-span-2 lg:col-span-1',
                  selected ? 'border-[var(--brand)] bg-[var(--color-surface-sunken)]' : 'border-[var(--color-line)] hover:border-[var(--color-border-strong)]',
                )}
              >
                <span className="flex items-center justify-between gap-2">
                  <Icon className="size-4 shrink-0 text-[var(--color-ink-muted)]" aria-hidden />
                  {summary.isLoading ? (
                    <Loader2 className="size-4 animate-spin text-[var(--color-ink-subtle)]" aria-hidden />
                  ) : total === 0 ? (
                    <CheckCircle2 className="size-4 text-[var(--color-status-won)]" aria-hidden />
                  ) : (
                    <span className="t-h3 tabular-nums text-[var(--color-danger)]" data-testid={`repair-count-${k}`}>
                      {formatNumber(total, i18n.language)}
                      {row?.more ? '+' : ''}
                    </span>
                  )}
                </span>
                <span className="mt-1 block truncate t-body font-medium" title={t(`dataQuality.repairs.kind.${k}`)}>
                  {t(`dataQuality.repairs.kind.${k}`)}
                </span>
                {(row?.needs_person ?? 0) > 0 && (
                  <span className="mt-1 inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem]">
                    <AlertTriangle className="size-3 text-[var(--color-danger)]" aria-hidden />
                    {t('dataQuality.repairs.needsPerson', { count: row?.needs_person })}
                  </span>
                )}
              </button>
            )
          })}
        </div>

        {tab === 'proposals' ? (
          <ProposalPanel kind={kind} canApply={canApply} onChanged={refresh} />
        ) : (
          <AppliedPanel rows={applied.data ?? []} canApply={canApply} loading={applied.isLoading} onChanged={refresh} toast={toast} />
        )}
      </CardBody>
    </Card>
  )
}

function ProposalPanel({ kind, canApply, onChanged }: { kind: RepairKind; canApply: boolean; onChanged: () => void }) {
  const { t } = useTranslation()
  const translateError = useApiError()
  const toast = useUi((s) => s.toast)

  const preview = useInfiniteQuery({
    queryKey: ['repairs', 'preview', kind],
    queryFn: ({ pageParam }) => fetchRepairPreview(kind, pageParam),
    initialPageParam: null as string | null,
    getNextPageParam: (last) => last.next,
  })

  const items = useMemo(() => preview.data?.pages.flatMap((p) => p.items) ?? [], [preview.data])
  const fixable = items.filter((i) => i.applicable)
  const parity = preview.data?.pages[0]?.meta.parity

  const apply = useMutation({
    mutationFn: (keys: string[]) => applyRepairs(kind, keys),
    onSuccess: (result) => {
      toast(t('dataQuality.repairs.done', { count: result.applied.length }), 'success')
      onChanged()
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  if (preview.isError) return <ErrorState message={translateError(preview.error)} onRetry={() => void preview.refetch()} />

  return (
    <div className="space-y-2" data-testid={`repair-panel-${kind}`}>
      <div className="flex flex-wrap items-center gap-2">
        <span className="t-caption">{t(`dataQuality.repairs.about.${kind}`)}</span>
        {parity && (
          <span
            data-testid="repair-parity"
            className={cn('inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[0.75rem]', parity.differ.length ? 'bg-[var(--color-danger)] text-white' : 'bg-[var(--color-chrome-fill)]')}
          >
            {parity.differ.length === 0 ? <CheckCircle2 className="size-3 text-[var(--color-status-won)]" aria-hidden /> : <AlertTriangle className="size-3" aria-hidden />}
            {parity.differ.length === 0 ? t('dataQuality.repairs.parityOk', { count: parity.checked }) : t('dataQuality.repairs.parityBad', { rules: parity.differ.map((d) => d.rule).join('، ') })}
          </span>
        )}
        {canApply && fixable.length > 0 && (
          <button
            type="button"
            data-testid="repair-apply-all"
            disabled={apply.isPending}
            onClick={() => apply.mutate(fixable.slice(0, 40).map((i) => i.key))}
            className="pressable ms-auto inline-flex items-center gap-1.5 rounded-full bg-[var(--brand)] px-3 py-1 text-[0.875rem] font-medium text-[var(--brand-ink)] disabled:opacity-60"
          >
            {apply.isPending ? <Loader2 className="size-3.5 animate-spin" aria-hidden /> : <GitMerge className="size-3.5" aria-hidden />}
            {t('dataQuality.repairs.applyShown', { count: Math.min(fixable.length, 40) })}
          </button>
        )}
      </div>

      {preview.isLoading ? (
        <div className="flex items-center gap-2 py-4 t-caption"><Loader2 className="size-4 animate-spin" aria-hidden />{t('dataQuality.repairs.scanning')}</div>
      ) : items.length === 0 ? (
        <div className="flex items-center gap-2 py-4" data-testid="repair-empty">
          <CheckCircle2 className="size-4 text-[var(--color-status-won)]" aria-hidden />
          <span className="t-body">{t('dataQuality.repairs.clean')}</span>
        </div>
      ) : (
        <ul className="divide-y divide-[var(--color-line)]" data-testid="repair-rows">
          {items.map((item) => (
            <ProposalRow key={item.key} item={item} canApply={canApply} busy={apply.isPending && apply.variables?.includes(item.key)} onApply={() => apply.mutate([item.key])} />
          ))}
        </ul>
      )}

      {preview.hasNextPage && (
        <button
          type="button"
          data-testid="repair-more"
          disabled={preview.isFetchingNextPage}
          onClick={() => void preview.fetchNextPage()}
          className="pressable inline-flex items-center gap-1.5 rounded-full bg-[var(--color-chrome-fill)] px-3 py-1 text-[0.875rem] font-medium"
        >
          {preview.isFetchingNextPage && <Loader2 className="size-3.5 animate-spin" aria-hidden />}
          {t('dataQuality.repairs.more')}
        </button>
      )}
    </div>
  )
}

function ProposalRow({ item, canApply, busy, onApply }: { item: RepairProposal; canApply: boolean; busy: boolean; onApply: () => void }) {
  const { t } = useTranslation()
  const keep = item.extra.keep as { name?: string } | undefined
  const moves = (item.extra.moves ?? {}) as Record<string, number>

  return (
    <li className="flex flex-wrap items-center gap-x-3 gap-y-1.5 py-2" data-testid="repair-row">
      <span className="min-w-0 max-w-full flex-1 basis-40 truncate t-body font-medium" title={item.label}>
        {isLeadKey(item.key) ? (
          <Link to={`/leads/${item.key}`} className="hover:underline">{item.label || '—'}</Link>
        ) : (
          item.label || '—'
        )}
      </span>

      <span className="flex min-w-0 flex-wrap items-center gap-1">
        {keep ? (
          <>
            <ArrowLeft className="size-3.5 text-[var(--color-ink-subtle)] rtl:rotate-0 ltr:rotate-180" aria-hidden />
            <Chip title={keep.name ?? ''}>{t('dataQuality.repairs.mergeInto', { name: keep.name ?? '—' })}</Chip>
            {Object.entries(moves).map(([table, n]) => (
              <Chip key={table} muted>{t(`dataQuality.repairs.moves.${table}`, { defaultValue: table, count: n })}</Chip>
            ))}
          </>
        ) : item.changes.length > 0 ? (
          item.changes.slice(0, 4).map((c, i) => <ChangeChip key={`${c.field}-${i}`} change={c} />)
        ) : (
          <Chip muted>{t(`dataQuality.repairs.evidence.${item.evidence ?? 'none'}`, { defaultValue: '' })}</Chip>
        )}
        {item.changes.length > 4 && <Chip muted>{`+${item.changes.length - 4}`}</Chip>}
        {item.evidence && item.applicable && <Hint text={t(`dataQuality.repairs.evidence.${item.evidence}`, { defaultValue: item.evidence })} />}
      </span>

      {item.applicable ? (
        canApply && (
          <button
            type="button"
            data-testid="repair-apply"
            disabled={busy}
            onClick={onApply}
            className="pressable ms-auto inline-flex items-center gap-1 rounded-full bg-[var(--brand)] px-2.5 py-0.5 text-[0.8125rem] font-medium text-[var(--brand-ink)] disabled:opacity-60"
          >
            {busy && <Loader2 className="size-3 animate-spin" aria-hidden />}
            {t('dataQuality.repairs.apply')}
          </button>
        )
      ) : (
        <span className="ms-auto"><Chip warn>{t('dataQuality.repairs.personDecides')}</Chip></span>
      )}
    </li>
  )
}

function ChangeChip({ change }: { change: RepairChange }) {
  const { t } = useTranslation()
  const name = t(`dataQuality.repairs.field.${change.field}`, { defaultValue: change.field })
  const link = change.after === null && change.field.endsWith('_ref_id')
  const before = change.before ?? '—'
  const after = link ? '✓' : (change.after ?? '—')

  return (
    <Chip title={`${name}: ${before} ← ${after}`}>
      <span className="font-medium">{name}</span>
      <span className="opacity-70">{shorten(before)}</span>
      <ArrowLeft className="size-3 shrink-0 rtl:rotate-0 ltr:rotate-180" aria-hidden />
      <span>{shorten(after)}</span>
    </Chip>
  )
}

function shorten(value: string) {
  return value.length > 18 ? `${value.slice(0, 17)}…` : value
}

function Chip({ children, title, muted, warn }: { children: React.ReactNode; title?: string; muted?: boolean; warn?: boolean }) {
  return (
    <span
      title={title}
      className={cn(
        'inline-flex min-w-0 max-w-full items-center gap-1 truncate rounded-full px-2 py-0.5 text-[0.75rem]',
        warn ? 'bg-[var(--color-danger)] text-white' : muted ? 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]' : 'bg-[var(--color-surface-sunken)]',
      )}
    >
      {children}
    </span>
  )
}

function AppliedPanel({ rows, canApply, loading, onChanged, toast }: { rows: AppliedRepair[]; canApply: boolean; loading: boolean; onChanged: () => void; toast: (m: string, tone?: 'success' | 'error') => void }) {
  const { t } = useTranslation()
  const translateError = useApiError()

  const undo = useMutation({
    mutationFn: undoRepair,
    onSuccess: (result) => {
      toast(result.conflicts > 0 ? t('dataQuality.repairs.undoneSome', { count: result.conflicts }) : t('dataQuality.repairs.undone'), 'success')
      onChanged()
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  if (loading) return <div className="flex items-center gap-2 py-4"><Loader2 className="size-4 animate-spin" aria-hidden /></div>

  if (rows.length === 0) {
    return (
      <div className="flex items-center gap-2 py-4" data-testid="repair-applied-empty">
        <CheckCircle2 className="size-4 text-[var(--color-ink-subtle)]" aria-hidden />
        <span className="t-body">{t('dataQuality.repairs.nothingApplied')}</span>
      </div>
    )
  }

  return (
    <ul className="divide-y divide-[var(--color-line)]" data-testid="repair-applied">
      {rows.map((row) => {
        const Icon = ICONS[row.kind] ?? Wrench
        const days = undoDaysLeft(row.expires_at)

        return (
          <li key={row.id} className="flex flex-wrap items-center gap-x-3 gap-y-1.5 py-2" data-testid="repair-applied-row">
            <Icon className="size-4 shrink-0 text-[var(--color-ink-muted)]" aria-hidden />
            <span className="min-w-0 max-w-full flex-1 basis-40 truncate t-body font-medium" title={row.label ?? ''}>{row.label || '—'}</span>
            <span className="flex min-w-0 flex-wrap items-center gap-1">
              <Chip muted>{t(`dataQuality.repairs.kind.${row.kind}`)}</Chip>
              {row.fields.slice(0, 3).map((f) => <Chip key={f}>{t(`dataQuality.repairs.field.${f}`, { defaultValue: f })}</Chip>)}
            </span>
            {row.can_undo ? (
              <span className="ms-auto flex items-center gap-1.5">
                <Chip muted>{t('dataQuality.repairs.daysLeft', { count: days })}</Chip>
                {canApply && (
                  <button
                    type="button"
                    data-testid="repair-undo"
                    disabled={undo.isPending}
                    onClick={() => undo.mutate(row.id)}
                    className="pressable inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem] font-medium disabled:opacity-60"
                  >
                    <Undo2 className="size-3" aria-hidden />
                    {t('dataQuality.repairs.undo')}
                  </button>
                )}
              </span>
            ) : (
              <span className="ms-auto"><Chip muted>{row.status === 'undone' ? t('dataQuality.repairs.wasUndone') : t('dataQuality.repairs.expired')}</Chip></span>
            )}
          </li>
        )
      })}
    </ul>
  )
}
