import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Mail, MessageCircle, Plus, SlidersHorizontal } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { can, useAuth } from '@/stores/auth'
import { Button, CompactList, CompactRow, DetailSheet, Skeleton } from '@/components/ui'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { fetchLibrary, fillParts, installFromLibrary, SAMPLE, STAGES, variablesIn, type LibraryEntry, type Stage, type VariableValues } from '@/features/messaging'
import { ChoiceChips } from './ChoiceChips'
import { FilledText } from './FilledText'
import { PhoneFrame } from './PhoneFrame'
import { LoadFailedStrip } from './LoadFailedStrip'
import { VariableBar } from './VariableBar'
import { cn } from '@/lib/cn'

/**
 * Ready-made messages for each moment of the journey. Each card shows the message as the customer reads it — a phone
 * for WhatsApp, a mail canvas for email — and adds it to the workspace switched off, to be read, edited and turned on.
 */
export function TemplateLibrary({ only }: { only?: 'whatsapp' | 'email' } = {}) {
  const { t } = useTranslation()
  const editable = can.editMessages(useAuth((s) => s.user))
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const [stage, setStage] = useState<'all' | Stage>('all')
  const [channel, setChannel] = useState<'all' | 'whatsapp' | 'email'>(only ?? 'all')
  // What the previews are filled with: the sample values until somebody types, or picks a real customer.
  const [open, setOpen] = useState<string | null>(null)
  const [values, setValues] = useState<VariableValues>(SAMPLE)
  // The fields that fill the previews are one tap away, not a standing block on a phone.
  const [showVars, setShowVars] = useState(false)

  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['message-templates', 'library'], queryFn: fetchLibrary })

  const install = useMutation({
    mutationFn: (keys: string[]) => installFromLibrary(keys),
    onSuccess: (result) => {
      toast(t('messaging.library.added', { n: result.installed.length }), 'success')
      void queryClient.invalidateQueries({ queryKey: ['message-templates'] })
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  if (isLoading) return <Skeleton className="h-64" />
  if (isError || !data) return <LoadFailedStrip testId="library-failed" onRetry={() => void refetch()} />

  const shown = data.entries.filter((e) => (stage === 'all' || e.stage === stage) && (channel === 'all' || e.channel === channel))
  const names = variablesIn(shown.flatMap((e) => [e.body, e.subject, e.design?.heading]))
  const opened = data.entries.find((e) => e.key === open) ?? null
  const missing = shown.filter((e) => e.installed_id === null).map((e) => e.key)

  return (
    <div className="space-y-3" data-testid="template-library">
      <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
        <ChoiceChips label={t('messaging.library.stage')} value={stage} onChange={setStage} testId="library-stage" options={[{ key: 'all', label: t('studio.all') }, ...STAGES.map((s) => ({ key: s, label: t(`messaging.stage.${s}`) }))]} />
        {!only && <ChoiceChips label={t('messaging.channel')} value={channel} onChange={setChannel} tone="soft" testId="library-channel" options={[{ key: 'all', label: t('studio.all') }, { key: 'whatsapp', label: t('messaging.whatsapp') }, { key: 'email', label: t('messaging.email') }]} />}
        {names.length > 0 && (
          <button type="button" onClick={() => setShowVars((v) => !v)} aria-pressed={showVars} title={t('messaging.library.variables')} aria-label={t('messaging.library.variables')} data-testid="library-variables-toggle" className={cn('pressable ms-auto grid size-9 place-items-center rounded-full', showVars ? 'bg-[var(--brand-soft)] text-[var(--brand-text)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
            <SlidersHorizontal className="size-4" aria-hidden />
          </button>
        )}
        <Button size="sm" variant="outline" className={names.length > 0 ? undefined : 'ms-auto'} icon={<Plus className="size-4" />} disabled={!editable || missing.length === 0} title={editable ? undefined : t('studio.readOnly')} loading={install.isPending} onClick={() => install.mutate(missing)} data-testid="library-add-all">
          {t('messaging.library.addShown', { n: missing.length })}
        </Button>
      </div>

      {names.length > 0 && showVars && <VariableBar names={names} values={values} onChange={setValues} onReset={() => setValues(SAMPLE)} />}

      <CompactList testId="library-grid" label={t('messaging.library.stage')}>
        {shown.map((entry) => (
          <LibraryRow key={entry.key} entry={entry} values={values} busy={install.isPending || !editable} onOpen={() => setOpen(entry.key)} onAdd={() => install.mutate([entry.key])} />
        ))}
      </CompactList>

      {opened && (
        <DetailSheet
          open onClose={() => setOpen(null)} testId="library-sheet"
          title={opened.name.replace(/^مكتبة:\s*/, '')} subtitle={t(`messaging.stage.${opened.stage}`)}
          actions={opened.installed_id
            ? <span className="inline-flex items-center gap-1.5 text-[0.875rem] font-semibold text-[var(--brand-text)]" data-testid="library-installed"><Check className="size-4" aria-hidden />{t('messaging.library.installed')}</span>
            : <Button size="sm" variant="outline" icon={<Plus className="size-4" />} disabled={!editable || install.isPending} onClick={() => install.mutate([opened.key])} data-testid="library-sheet-add">{t('messaging.library.add')}</Button>}
        >
          {opened.channel === 'whatsapp'
            ? <PhoneFrame title={t('messaging.you')} text={<FilledText text={opened.body} values={values} />} />
            : <MailCanvas entry={opened} values={values} />}
        </DetailSheet>
      )}
    </div>
  )
}

function LibraryRow({ entry, values, busy, onOpen, onAdd }: { entry: LibraryEntry; values: VariableValues; busy: boolean; onOpen: () => void; onAdd: () => void }) {
  const { t } = useTranslation()
  const name = entry.name.replace(/^مكتبة:\s*/, '')
  const line = fillParts(entry.channel === 'email' ? entry.subject ?? entry.body : entry.body, values).map((p) => p.text).join('')

  return (
    <CompactRow
      testId={`library-${entry.key}`} tone={entry.installed_id ? 'good' : 'neutral'} icon={entry.channel === 'email' ? Mail : MessageCircle}
      mark={entry.installed_id ? t('messaging.library.installed') : t(`messaging.stage.${entry.stage}`)}
      title={name} subtitle={line} onOpen={onOpen}
      action={entry.installed_id
        ? <Check className="size-4 text-[var(--brand-text)]" aria-label={t('messaging.library.installed')} />
        : <Button size="sm" variant="outline" icon={<Plus className="size-4" />} disabled={busy} onClick={onAdd} aria-label={t('messaging.library.add')} data-testid="library-add" />}
    />
  )
}

/** An email as a small canvas: subject line, a heading, the words, and the divider the writer arranged. */
function MailCanvas({ entry, values }: { entry: LibraryEntry; values: VariableValues }) {
  const heading = entry.design?.heading ?? null

  return (
    <div className="overflow-hidden rounded-[var(--radius-card)] border border-[var(--color-line)] bg-white text-[#1c1c1c]">
      <div className="truncate border-b border-[#eee] bg-[#fafafa] px-3 py-1.5 text-[0.8125rem] font-semibold" title={entry.subject ?? ''} dir="auto"><FilledText text={entry.subject ?? ''} values={values} /></div>
      <div className="h-1 bg-[var(--brand)]" />
      <div className="space-y-2 px-3 py-3">
        {heading && <p className="text-[0.9375rem] font-extrabold" dir="auto"><FilledText text={heading} values={values} /></p>}
        <p className="line-clamp-6 whitespace-pre-wrap break-words text-[0.8125rem] leading-relaxed" dir="auto"><FilledText text={entry.body} values={values} /></p>
      </div>
    </div>
  )
}
