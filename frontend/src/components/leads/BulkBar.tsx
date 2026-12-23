import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { BadgeCheck, Flame, Tag, Trash2, UserPlus, Workflow, X } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { QualifyChips } from '@/components/leads/QualifyChips'
import { Button, Modal, Textarea } from '@/components/ui'
import { useApiError } from '@/hooks/useApiError'
import { bulkLeads, fetchLostReasons, type BulkAction, type BulkResult } from '@/features/leads'
import { useUi } from '@/stores/ui'
import type { LeadStatus, LeadTemperature } from '@/types/api'

/** Board columns plus the exits: the same stages a person can move one lead to. */
const STAGES: LeadStatus[] = ['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation', 'won', 'lost', 'invalid', 'no_response']
const TEMPERATURES: LeadTemperature[] = ['hot', 'warm', 'cold']

interface Person { id: string; name: string }

/**
 * What can be done to the leads ticked on the list: hand them over, move their stage, set their heat, tag them or
 * remove them. The server applies each one through the same rules as a single lead and says what it skipped, so this
 * bar only collects the choice. Losing needs its reason and deleting needs a second press.
 */
export function BulkBar({ ids, people, canAssign, canDelete, onClear }: {
  ids: string[]
  people: Person[]
  canAssign: boolean
  canDelete: boolean
  onClear: () => void
}) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const [open, setOpen] = useState<BulkAction | null>(null)
  const [assignee, setAssignee] = useState<string>('')
  const [stage, setStage] = useState<string>('')
  const [reason, setReason] = useState('')
  const [note, setNote] = useState('')
  const [temperature, setTemperature] = useState<string>('')
  const [addTags, setAddTags] = useState<string[]>([])
  const [removeTags, setRemoveTags] = useState<string[]>([])
  const [draft, setDraft] = useState('')
  const [removing, setRemoving] = useState(false)
  const [qualifying, setQualifying] = useState(false)

  const { data: reasons = [] } = useQuery({ queryKey: ['lost-reasons'], queryFn: fetchLostReasons, enabled: open === 'status' && stage === 'lost' })

  const close = () => {
    setOpen(null); setAssignee(''); setStage(''); setReason(''); setNote(''); setTemperature('')
    setAddTags([]); setRemoveTags([]); setDraft(''); setRemoving(false)
  }

  const run = useMutation({
    mutationFn: (action: BulkAction) => bulkLeads({
      action,
      ids,
      ...(action === 'assign' ? { assigned_to: assignee === 'none' ? null : assignee } : {}),
      ...(action === 'status' ? { status: stage as LeadStatus, ...(stage === 'lost' ? { lost_reason_id: reason, ...(note ? { lost_note: note } : {}) } : {}) } : {}),
      ...(action === 'temperature' ? { temperature: temperature as LeadTemperature } : {}),
      ...(action === 'tags' ? { add_tags: addTags, remove_tags: removeTags } : {}),
      ...(action === 'delete' ? { confirm: true } : {}),
    }),
    onSuccess: (result: BulkResult) => {
      const skipped = result.skipped.length
      toast(result.done === 0 ? t('leads.bulk.none') : skipped > 0 ? t('leads.bulk.doneSkipped', { done: result.done, skipped }) : t('leads.bulk.done', { count: result.done }), result.done === 0 ? 'info' : 'success')
      void queryClient.invalidateQueries({ queryKey: ['leads'] })
      void queryClient.invalidateQueries({ queryKey: ['lead-tags'] })
      void queryClient.invalidateQueries({ queryKey: ['pipeline'] })
      close()
      onClear()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const addTag = () => {
    const tag = draft.trim().replace(/\s+/g, ' ').slice(0, 32)
    setDraft('')
    if (tag === '') return
    if (removing) setRemoveTags((current) => (current.includes(tag) ? current : [...current, tag]))
    else setAddTags((current) => (current.includes(tag) ? current : [...current, tag]))
  }

  const action = (key: BulkAction, Icon: LucideIcon, label: string, tone?: 'danger') => (
    <button
      key={key}
      type="button"
      title={label}
      aria-label={label}
      data-testid={`bulk-${key}`}
      onClick={() => setOpen(key)}
      className={`pressable inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-[0.875rem] font-medium hover:bg-[var(--color-surface-sunken)] ${tone === 'danger' ? 'text-[var(--color-status-lost)]' : ''}`}
    >
      <Icon className="size-4" aria-hidden />
      <span className="hidden sm:inline">{label}</span>
    </button>
  )

  const footer = (key: BulkAction, ready: boolean, danger = false) => (
    <>
      <Button variant="ghost" onClick={close}>{t('common.cancel')}</Button>
      <Button variant={danger ? 'danger' : 'primary'} disabled={!ready} loading={run.isPending} onClick={() => run.mutate(key)} data-testid="bulk-apply">
        {danger ? t('common.confirm') : t('leads.bulk.apply')}
      </Button>
    </>
  )

  return (
    <>
      <div
        role="toolbar"
        aria-label={t('leads.bulk.selected', { count: ids.length })}
        data-testid="bulk-bar"
        className="sticky bottom-3 z-20 mx-auto my-3 flex w-fit max-w-full flex-wrap items-center justify-center gap-1 rounded-full border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-1.5 shadow-lg"
      >
        <span className="px-2 text-[0.9375rem] font-semibold tabular-nums" data-testid="bulk-count">{t('leads.bulk.selected', { count: ids.length })}</span>
        {canAssign && action('assign', UserPlus, t('leads.bulk.assign'))}
        <button type="button" title={t('qualify.title')} aria-label={t('qualify.title')} data-testid="bulk-qualify" onClick={() => setQualifying(true)}
          className="pressable inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-[0.875rem] font-medium hover:bg-[var(--color-surface-sunken)]">
          <BadgeCheck className="size-4" aria-hidden />
          <span className="hidden sm:inline">{t('qualify.title')}</span>
        </button>
        {action('status', Workflow, t('leads.bulk.stage'))}
        {action('temperature', Flame, t('leads.bulk.temperature'))}
        {action('tags', Tag, t('leads.bulk.tags'))}
        {canDelete && action('delete', Trash2, t('leads.bulk.delete'), 'danger')}
        <button type="button" aria-label={t('leads.bulk.clear')} title={t('leads.bulk.clear')} onClick={onClear} className="pressable grid size-8 place-items-center rounded-full hover:bg-[var(--color-surface-sunken)]">
          <X className="size-4" aria-hidden />
        </button>
      </div>

      <Modal open={qualifying} onClose={() => setQualifying(false)} title={t('qualify.title')} size="sm">
        <QualifyChips ids={ids} testId="bulk-qualify-chips" onDone={() => { setQualifying(false); onClear() }} />
      </Modal>

      <Modal open={open === 'assign'} onClose={close} title={t('leads.bulk.assign')} size="sm" footer={footer('assign', assignee !== '')}>
        <OptionChips
          label={t('leads.bulk.assign')}
          testId="bulk-assignee"
          value={assignee}
          onChange={setAssignee}
          options={[...people.map((p) => ({ key: p.id, label: p.name })), { key: 'none', label: t('leads.bulk.nobody') }]}
        />
      </Modal>

      <Modal open={open === 'status'} onClose={close} title={t('leads.bulk.stage')} size="sm" footer={footer('status', stage !== '' && (stage !== 'lost' || reason !== ''))}>
        <div className="space-y-4">
          <OptionChips label={t('leads.bulk.stage')} testId="bulk-stage" value={stage} onChange={setStage} options={STAGES.map((s) => ({ key: s, label: t(`status.${s}`) }))} />
          {stage === 'lost' && (
            <>
              <OptionChips label={t('leads.lostReason')} testId="bulk-lost-reason" value={reason} onChange={setReason} options={reasons.map((r) => ({ key: String(r.id), label: r.label }))} />
              <Textarea label={t('leads.lostNote')} hint={t('common.optional')} value={note} onChange={(e) => setNote(e.target.value)} />
            </>
          )}
        </div>
      </Modal>

      <Modal open={open === 'temperature'} onClose={close} title={t('leads.bulk.temperature')} size="sm" footer={footer('temperature', temperature !== '')}>
        <OptionChips label={t('leads.bulk.temperature')} testId="bulk-temperature" value={temperature} onChange={setTemperature} options={TEMPERATURES.map((x) => ({ key: x, label: t(`temperature.${x}`) }))} />
      </Modal>

      <Modal open={open === 'tags'} onClose={close} title={t('leads.bulk.tags')} size="sm" footer={footer('tags', addTags.length + removeTags.length > 0)}>
        <div className="space-y-3">
          <OptionChips
            label={t('leads.bulk.tags')}
            testId="bulk-tag-mode"
            value={removing ? 'remove' : 'add'}
            onChange={(key) => setRemoving(key === 'remove')}
            options={[{ key: 'add', label: t('leads.bulk.addTags') }, { key: 'remove', label: t('leads.bulk.removeTags') }]}
          />
          <input
            value={draft}
            onChange={(e) => setDraft(e.target.value)}
            onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addTag() } }}
            maxLength={32}
            placeholder={t('leads.bulk.tagPlaceholder')}
            aria-label={t('leads.bulk.tags')}
            data-testid="bulk-tag-input"
            className="field w-full"
          />
          <div className="flex flex-wrap gap-1.5" data-testid="bulk-tag-list">
            {[...addTags.map((x) => ({ x, remove: false })), ...removeTags.map((x) => ({ x, remove: true }))].map(({ x, remove }) => (
              <button
                key={`${remove}-${x}`}
                type="button"
                title={x}
                onClick={() => (remove ? setRemoveTags((c) => c.filter((y) => y !== x)) : setAddTags((c) => c.filter((y) => y !== x)))}
                className={`pressable inline-flex max-w-40 items-center gap-1 rounded-full px-2.5 py-1 text-[0.875rem] ${remove ? 'bg-[color-mix(in_srgb,var(--color-status-lost)_14%,transparent)] text-[var(--color-status-lost)]' : 'bg-[var(--color-chrome-fill)]'}`}
              >
                <span className="truncate">{remove ? '−' : '+'} {x}</span><X className="size-3" aria-hidden />
              </button>
            ))}
          </div>
        </div>
      </Modal>

      <Modal open={open === 'delete'} onClose={close} title={t('leads.bulk.deleteTitle', { count: ids.length })} description={t('leads.bulk.deleteBody')} size="sm" footer={footer('delete', true, true)}>
        <p className="sr-only">{t('leads.bulk.deleteBody')}</p>
      </Modal>
    </>
  )
}
