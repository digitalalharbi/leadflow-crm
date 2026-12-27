import { useEffect, useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, Mail, Plus, Send, Trash2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { can, useAuth } from '@/stores/auth'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { Button, Card, CardBody, EmptyState, Input, Skeleton, Textarea } from '@/components/ui'
import {
  createMessageTemplate, deleteMessageTemplate, fetchMessageTemplates, updateMessageTemplate,
} from '@/features/conversations'
import { previewEmail, testEmail, type EmailDesign } from '@/features/emailStudio'
import type { MessageTemplate } from '@/types/api'
import { cn } from '@/lib/cn'
import { Hint } from '@/components/boards'
import { OptionChips } from '@/components/boards/FilterChips'
import { insertVariable, unknownPlaceholders } from '@/features/templateText'
import { BlockList } from './BlockList'

/**
 * Writing a customer email and seeing it as the customer will, side by side.
 * The preview is the server's own rendering, so it cannot differ from what is sent.
 */
const ACCENTS = ['#1D5E52', '#2563EB', '#7C3AED', '#DB2777', '#EA580C', '#0F172A']

export function EmailStudio() {
  const { t } = useTranslation()
  const editable = can.editMessages(useAuth((s) => s.user))
  const [selected, setSelected] = useState<string | 'new' | null>(null)
  const { data, isLoading } = useQuery({
    queryKey: ['message-templates', 'email', 'all'],
    queryFn: () => fetchMessageTemplates(true, 'email'),
  })

  if (isLoading) return <Skeleton className="h-64" />

  const templates = data?.templates ?? []
  const current = selected === 'new' ? null : templates.find((item) => item.id === selected) ?? templates[0] ?? null

  return (
    <div className="grid gap-3 lg:grid-cols-[15rem_minmax(0,1fr)]">
      <Card>
        <CardBody>
          <Button size="sm" variant="outline" className="mb-2 w-full" icon={<Plus className="size-4" />} onClick={() => setSelected('new')} disabled={!editable} title={editable ? undefined : t('studio.readOnly')} data-testid="new-email-template">
            {t('studio.add')}
          </Button>
          <ul className="flex flex-wrap gap-2 lg:block lg:space-y-1" data-testid="email-templates">
            {templates.map((template) => (
              <li key={template.id} className="min-w-0 max-w-full">
                <button
                  type="button"
                  onClick={() => setSelected(template.id)}
                  aria-current={selected !== 'new' && current?.id === template.id}
                  className={cn(
                    'block w-full max-w-48 truncate rounded-[var(--radius-card)] px-3 py-2 text-start text-sm lg:max-w-none',
                    selected !== 'new' && current?.id === template.id ? 'bg-[var(--brand-soft)] font-semibold' : 'hover:bg-[var(--color-surface-muted)]',
                    !template.is_active && 'opacity-60',
                  )}
                >
                  <span title={template.name}>{template.name}</span>
                </button>
              </li>
            ))}
          </ul>
        </CardBody>
      </Card>

      {selected === 'new' || current ? (
        <TemplateEditor
          key={selected === 'new' ? 'new' : current?.id}
          template={selected === 'new' ? null : current}
          variables={data?.variables ?? []}
          onSaved={setSelected}
        />
      ) : (
        <Card><CardBody><EmptyState icon={<Mail className="size-6" aria-hidden />} title={t('studio.empty')} body={t('studio.emptyHint')} /></CardBody></Card>
      )}
    </div>
  )
}

function TemplateEditor({
  template,
  variables,
  onSaved,
}: {
  template: MessageTemplate | null
  variables: string[]
  onSaved: (id: string | null) => void
}) {
  const { t } = useTranslation()
  const editable = can.editMessages(useAuth((s) => s.user))
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  // Where the cursor was last, so a variable lands there and not at the end.
  const cursor = useRef<number | null>(null)
  const [field, setField] = useState<'subject' | 'body'>('body')
  const [pane, setPane] = useState<'write' | 'look' | 'preview'>('write')
  const [device, setDevice] = useState<'phone' | 'desktop'>('phone')

  const [name, setName] = useState(template?.name ?? '')
  const [subject, setSubject] = useState(template?.subject ?? '')
  const [body, setBody] = useState(template?.body ?? '')
  const [design, setDesign] = useState<EmailDesign>(template?.design ?? { show_logo: true })

  const change = (patch: EmailDesign) => setDesign((now) => ({ ...now, ...patch }))
  const insert = (variable: string) => {
    const next = insertVariable(field === 'subject' ? subject : body, cursor.current, variable)
    if (field === 'subject') setSubject(next.text)
    else setBody(next.text)
    cursor.current = next.cursor
  }
  // What the server would remove before a customer reads it: shown as a warning, never sent as typed.
  const dropped = unknownPlaceholders(`${subject}\n${body}\n${design.heading ?? ''}`, variables)

  // A button address is only worth previewing once it is one; half-typed it would be refused.
  const clean: EmailDesign = {
    ...design,
    button_url: /^https?:\/\/\S+\.\S+/.test(design.button_url ?? '') ? design.button_url : null,
    blocks: (design.blocks ?? []).map((block) => ({ ...block, url: /^https?:\/\/\S+\.\S+/.test(block.url ?? '') ? block.url : null })),
  }
  const draft = { subject: subject || t('studio.subject'), body: body || ' ', design: clean }
  const [settled, setSettled] = useState(draft)
  const serialised = JSON.stringify(draft)
  useEffect(() => {
    const timer = setTimeout(() => setSettled(JSON.parse(serialised) as typeof draft), 500)

    return () => clearTimeout(timer)
  }, [serialised])

  const user = useAuth((s) => s.user)
  const preview = useQuery({
    queryKey: ['email-preview', settled],
    queryFn: () => previewEmail({ ...settled, body: settled.body.trim() || '—' }),
    placeholderData: (previous) => previous,
    // The server answers a preview to whoever may read the area (automation.view) or sees every lead; a rep with neither is not refused asking.
    enabled: can.seeAllLeads(user) || can.has(user, 'automation.view'),
  })

  const refresh = () => void queryClient.invalidateQueries({ queryKey: ['message-templates'] })

  const save = useMutation({
    mutationFn: () => {
      const payload = { name, subject, body, design: clean, channel: 'email' as const }

      return template ? updateMessageTemplate(template.id, payload) : createMessageTemplate(payload)
    },
    onSuccess: (result) => {
      toast(t('templates.saved'), 'success')
      refresh()
      onSaved(result.template.id)
    },
    onError: (e) => toast(translateError(e), 'error'),
  })
  const test = useMutation({
    mutationFn: () => testEmail({ subject, body, design: clean }),
    onSuccess: (result) => toast(t('studio.testSent', { email: result.sent_to }), 'success'),
    onError: (e) => toast(translateError(e), 'error'),
  })
  const toggle = useMutation({
    mutationFn: () => updateMessageTemplate(template!.id, { is_active: !template!.is_active }),
    onSuccess: refresh,
    onError: (e) => toast(translateError(e), 'error'),
  })
  const remove = useMutation({
    mutationFn: () => deleteMessageTemplate(template!.id),
    onSuccess: () => {
      refresh()
      onSaved(null)
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  const written = subject.trim() !== '' && body.trim() !== ''

  return (
    <div className="grid min-w-0 gap-3 xl:grid-cols-2">
      <OptionChips
        className="xl:hidden"
        label={t('studio.preview')}
        testId="email-pane"
        value={pane}
        onChange={(key) => setPane(key as 'write' | 'look' | 'preview')}
        options={[{ key: 'write', label: t('studio.write') }, { key: 'look', label: t('studio.look') }, { key: 'preview', label: t('studio.preview') }]}
      />
      <Card className={cn('min-w-0', pane === 'preview' && 'hidden xl:block')}>
        <CardBody className="space-y-3">
          <div className={cn('space-y-3', pane === 'look' && 'max-xl:hidden')}>
          <Input label={t('templates.name')} value={name} onChange={(e) => setName(e.target.value)} data-testid="email-template-name" />
          <Input label={t('studio.subject')} value={subject} onChange={(e) => setSubject(e.target.value)} onFocus={() => { setField('subject'); cursor.current = subject.length }} onSelect={(e) => { cursor.current = e.currentTarget.selectionStart }} data-testid="email-template-subject" />
          <Input label={t('studio.heading')} value={design.heading ?? ''} onChange={(e) => change({ heading: e.target.value })} />
          <Textarea onFocus={() => setField('body')} onSelect={(e) => { setField('body'); cursor.current = e.currentTarget.selectionStart }} label={t('templates.body')} rows={8} value={body} onChange={(e) => setBody(e.target.value)} data-testid="email-template-body" />
          <div className="flex flex-wrap gap-1.5" data-testid="email-variables">
            {variables.filter((variable) => variable !== 'link').map((variable) => (
              <button key={variable} type="button" onClick={() => insert(variable)} className="rounded-full border border-[var(--color-line)] px-2.5 py-1 text-[0.8125rem] hover:bg-[var(--color-surface-muted)]">
                + {t(`templates.variable.${variable}`, { defaultValue: variable })}
              </button>
            ))}
            {dropped.length > 0 && (
              <span className="inline-flex items-center gap-1 rounded-full bg-[var(--color-warning-soft,#fdf3dc)] px-2.5 py-1 text-[0.8125rem] text-[var(--color-warning,#8a5a00)]" data-testid="email-dropped" title={t('studio.dropped', { list: dropped.join(' ') })}>
                <AlertTriangle className="size-3.5" aria-hidden />
                <span dir="ltr" className="max-w-40 truncate">{dropped.join(' ')}</span>
              </span>
            )}
          </div>
          </div>
          <div className={cn('space-y-3', pane === 'write' && 'max-xl:hidden')}>
          <div className="grid gap-3 sm:grid-cols-2">
            <Input label={t('studio.buttonLabel')} value={design.button_label ?? ''} onChange={(e) => change({ button_label: e.target.value })} />
            <Input label={t('studio.buttonUrl')} dir="ltr" placeholder="https://" value={design.button_url ?? ''} onChange={(e) => change({ button_url: e.target.value })} />
          </div>
          <BlockList blocks={design.blocks ?? []} onChange={(blocks) => change({ blocks })} />
          <div className="flex flex-wrap items-center gap-3 text-sm" data-testid="email-style">
            <div className="flex items-center gap-1.5" role="group" aria-label={t('studio.accent')}>
              <button type="button" onClick={() => change({ accent: null })} aria-pressed={!design.accent} title={t('studio.brandAccent')} className={cn('size-7 rounded-full border-2 bg-[var(--brand)]', !design.accent ? 'border-[var(--color-ink)]' : 'border-transparent')} />
              {ACCENTS.map((color) => (
                <button key={color} type="button" onClick={() => change({ accent: color })} aria-pressed={design.accent === color} aria-label={color} style={{ background: color }} className={cn('size-7 rounded-full border-2', design.accent === color ? 'border-[var(--color-ink)]' : 'border-transparent')} />
              ))}
              <label className="relative size-7 cursor-pointer overflow-hidden rounded-full border border-dashed border-[var(--color-line)]" title={t('studio.accent')}>
                <input type="color" value={design.accent ?? '#1D5E52'} onChange={(e) => change({ accent: e.target.value })} className="absolute -inset-2 size-12 cursor-pointer opacity-0" />
                <span className="grid size-full place-items-center text-[var(--color-ink-subtle)]">+</span>
              </label>
            </div>
            <label className="flex items-center gap-2">
              <input type="checkbox" checked={design.show_logo ?? true} onChange={(e) => change({ show_logo: e.target.checked })} />
              {t('studio.showLogo')}
            </label>
          </div>
          </div>
          <div className="flex flex-wrap gap-2 border-t border-[var(--color-line)] pt-3">
            <Button loading={save.isPending} disabled={!editable || !name.trim() || !written} title={editable ? undefined : t('studio.readOnly')} onClick={() => save.mutate()} data-testid="save-email-template">{t('common.save')}</Button>
            <Button variant="outline" loading={test.isPending} disabled={!editable || !written} title={editable ? undefined : t('studio.readOnly')} onClick={() => test.mutate()} icon={<Send className="size-4" />} data-testid="test-email-template">{t('studio.test')}</Button>
            {template && (
              <>
                <Button variant="ghost" onClick={() => toggle.mutate()}>{template.is_active ? t('files.pause') : t('files.resume')}</Button>
                <Button variant="ghost" size="icon" disabled={!editable} aria-label={t('common.delete')} onClick={() => { if (window.confirm(t('studio.confirmDelete'))) remove.mutate() }} icon={<Trash2 className="size-4" />} />
              </>
            )}
          </div>
        </CardBody>
      </Card>

      <Card className={cn('min-w-0 xl:sticky xl:top-3 xl:self-start', pane === 'write' && 'hidden xl:block')}>
        <CardBody className="space-y-2">
          <div className="flex items-center justify-between gap-2">
            <p className="t-small flex min-w-0 items-center gap-1 font-semibold">
              <span className="min-w-0 truncate" title={preview.data?.subject} data-testid="email-preview-subject">{preview.data?.subject}</span>
              <Hint text={t('studio.previewNote')} />
            </p>
            <OptionChips
              label={t('studio.device')}
              testId="email-device"
              value={device}
              onChange={(key) => setDevice(key as 'phone' | 'desktop')}
              options={[{ key: 'phone', label: t('studio.phone') }, { key: 'desktop', label: t('studio.desktop') }]}
            />
          </div>
          <div className="rounded-[var(--radius-card)] bg-[var(--color-surface-muted)] p-2">
            <iframe title={t('studio.preview')} sandbox="" srcDoc={preview.data?.html ?? ''} className={cn('mx-auto h-[34rem] max-w-full rounded-[var(--radius-card)] border border-[var(--color-line)] bg-white transition-[width]', device === 'phone' ? 'w-[22rem]' : 'w-full')} data-testid="email-preview" />
          </div>
        </CardBody>
      </Card>
    </div>
  )
}
