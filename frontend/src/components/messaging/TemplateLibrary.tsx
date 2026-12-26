import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Mail, MessageCircle, Plus } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { can, useAuth } from '@/stores/auth'
import { Button, Card, CardBody, ErrorState, Skeleton } from '@/components/ui'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { fetchLibrary, installFromLibrary, SAMPLE, STAGES, variablesIn, type LibraryEntry, type Stage, type VariableValues } from '@/features/messaging'
import { ChoiceChips } from './ChoiceChips'
import { FilledText } from './FilledText'
import { PhoneFrame } from './PhoneFrame'
import { VariableBar } from './VariableBar'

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
  const [values, setValues] = useState<VariableValues>(SAMPLE)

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
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  const shown = data.entries.filter((e) => (stage === 'all' || e.stage === stage) && (channel === 'all' || e.channel === channel))
  const names = variablesIn(shown.flatMap((e) => [e.body, e.subject, e.design?.heading]))
  const missing = shown.filter((e) => e.installed_id === null).map((e) => e.key)

  return (
    <div className="space-y-3" data-testid="template-library">
      <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
        <ChoiceChips label={t('messaging.library.stage')} value={stage} onChange={setStage} testId="library-stage" options={[{ key: 'all', label: t('studio.all') }, ...STAGES.map((s) => ({ key: s, label: t(`messaging.stage.${s}`) }))]} />
        {!only && <ChoiceChips label={t('messaging.channel')} value={channel} onChange={setChannel} tone="soft" testId="library-channel" options={[{ key: 'all', label: t('studio.all') }, { key: 'whatsapp', label: t('messaging.whatsapp') }, { key: 'email', label: t('messaging.email') }]} />}
        <Button size="sm" variant="outline" className="ms-auto" icon={<Plus className="size-4" />} disabled={!editable || missing.length === 0} title={editable ? undefined : t('studio.readOnly')} loading={install.isPending} onClick={() => install.mutate(missing)} data-testid="library-add-all">
          {t('messaging.library.addShown', { n: missing.length })}
        </Button>
      </div>

      {names.length > 0 && <VariableBar names={names} values={values} onChange={setValues} onReset={() => setValues(SAMPLE)} />}

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3" data-testid="library-grid">
        {shown.map((entry) => (
          <LibraryCard key={entry.key} entry={entry} values={values} busy={install.isPending || !editable} onAdd={() => install.mutate([entry.key])} />
        ))}
      </div>
    </div>
  )
}

function LibraryCard({ entry, values, busy, onAdd }: { entry: LibraryEntry; values: VariableValues; busy: boolean; onAdd: () => void }) {
  const { t } = useTranslation()
  const Icon = entry.channel === 'email' ? Mail : MessageCircle
  const name = entry.name.replace(/^مكتبة:\s*/, '')

  return (
    <Card className="flex flex-col" data-testid={`library-${entry.key}`}>
      <CardBody className="flex h-full flex-col gap-3">
        <div className="flex items-center justify-between gap-2">
          <span className="flex min-w-0 items-center gap-2 font-semibold">
            <Icon className="size-4 shrink-0 text-[var(--color-ink-subtle)]" aria-hidden />
            <span className="truncate" title={name}>{name}</span>
          </span>
          <span className="shrink-0 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem] font-medium text-[var(--color-ink-muted)]">{t(`messaging.stage.${entry.stage}`)}</span>
        </div>

        <div className="flex-1">
          {entry.channel === 'whatsapp' ? (
            <PhoneFrame title={t('messaging.you')} text={<FilledText text={entry.body} values={values} />} />
          ) : (
            <MailCanvas entry={entry} values={values} />
          )}
        </div>

        {entry.installed_id ? (
          <span className="inline-flex items-center justify-center gap-1.5 rounded-[var(--radius-control)] bg-[var(--brand-soft)] px-3 py-2 text-[0.875rem] font-semibold text-[var(--brand-text)]" data-testid="library-installed">
            <Check className="size-4" aria-hidden />{t('messaging.library.installed')}
          </span>
        ) : (
          <Button size="sm" variant="outline" icon={<Plus className="size-4" />} disabled={busy} onClick={onAdd} data-testid="library-add">{t('messaging.library.add')}</Button>
        )}
      </CardBody>
    </Card>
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
