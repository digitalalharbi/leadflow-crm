import { useEffect, useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Mail, Plus, Send, Trash2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { Button, Card, CardBody, EmptyState, Input, Skeleton, Textarea } from '@/components/ui'
import {
  createMessageTemplate, deleteMessageTemplate, fetchMessageTemplates, updateMessageTemplate,
} from '@/features/conversations'
import { previewEmail, testEmail, type EmailDesign } from '@/features/emailStudio'
import type { MessageTemplate } from '@/types/api'
import { cn } from '@/lib/cn'
import { BlockList } from './BlockList'

/**
 * Writing a customer email and seeing it as the customer will, side by side.
 * The preview is the server's own rendering, so it cannot differ from what is sent.
 */
export function EmailStudio() {
  const { t } = useTranslation()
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
          <Button size="sm" variant="outline" className="mb-2 w-full" icon={<Plus className="size-4" />} onClick={() => setSelected('new')} data-testid="new-email-template">
            {t('studio.add')}
          </Button>
          <ul className="flex gap-2 overflow-x-auto lg:block lg:space-y-1" data-testid="email-templates">
            {templates.map((template) => (
              <li key={template.id} className="shrink-0">
                <button
                  type="button"
                  onClick={() => setSelected(template.id)}
                  aria-current={selected !== 'new' && current?.id === template.id}
                  className={cn(
                    'w-full rounded-[var(--radius-card)] px-3 py-2 text-start text-sm',
                    selected !== 'new' && current?.id === template.id ? 'bg-[var(--brand-soft)] font-semibold' : 'hover:bg-[var(--color-surface-muted)]',
                    !template.is_active && 'opacity-60',
                  )}
                >
                  {template.name}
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
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  // Where the cursor was last, so a variable lands there and not at the end.
  const cursor = useRef<number | null>(null)

  const [name, setName] = useState(template?.name ?? '')
  const [subject, setSubject] = useState(template?.subject ?? '')
  const [body, setBody] = useState(template?.body ?? '')
  const [design, setDesign] = useState<EmailDesign>(template?.design ?? { show_logo: true })

  const change = (patch: EmailDesign) => setDesign((now) => ({ ...now, ...patch }))
  const insert = (variable: string) => {
    const at = cursor.current ?? body.length
    setBody(`${body.slice(0, at)}{{${variable}}}${body.slice(at)}`)
    cursor.current = at + variable.length + 4
  }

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

  const preview = useQuery({
    queryKey: ['email-preview', settled],
    queryFn: () => previewEmail({ ...settled, body: settled.body.trim() || '—' }),
    placeholderData: (previous) => previous,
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
    <div className="grid gap-3 xl:grid-cols-2">
      <Card>
        <CardBody className="space-y-3">
          <Input label={t('templates.name')} value={name} onChange={(e) => setName(e.target.value)} data-testid="email-template-name" />
          <Input label={t('studio.subject')} value={subject} onChange={(e) => setSubject(e.target.value)} data-testid="email-template-subject" />
          <Input label={t('studio.heading')} value={design.heading ?? ''} onChange={(e) => change({ heading: e.target.value })} />
          <Textarea onSelect={(e) => { cursor.current = e.currentTarget.selectionStart }} label={t('templates.body')} rows={8} value={body} onChange={(e) => setBody(e.target.value)} data-testid="email-template-body" />
          <div className="flex flex-wrap gap-1.5" data-testid="email-variables">
            {variables.filter((variable) => variable !== 'link').map((variable) => (
              <button key={variable} type="button" onClick={() => insert(variable)} className="rounded-full border border-[var(--color-line)] px-2.5 py-1 text-[0.8125rem] hover:bg-[var(--color-surface-muted)]">
                + {t(`templates.variable.${variable}`, { defaultValue: variable })}
              </button>
            ))}
          </div>
          <div className="grid gap-3 sm:grid-cols-2">
            <Input label={t('studio.buttonLabel')} value={design.button_label ?? ''} onChange={(e) => change({ button_label: e.target.value })} />
            <Input label={t('studio.buttonUrl')} dir="ltr" placeholder="https://" value={design.button_url ?? ''} onChange={(e) => change({ button_url: e.target.value })} />
          </div>
          <BlockList blocks={design.blocks ?? []} onChange={(blocks) => change({ blocks })} />
          <div className="flex flex-wrap items-center gap-4 text-sm">
            <label className="flex items-center gap-2">
              {t('studio.accent')}
              <input type="color" value={design.accent ?? '#1D5E52'} onChange={(e) => change({ accent: e.target.value })} className="h-8 w-12 cursor-pointer rounded border border-[var(--color-line)]" />
            </label>
            {design.accent && <button type="button" className="underline" onClick={() => change({ accent: null })}>{t('studio.brandAccent')}</button>}
            <label className="flex items-center gap-2">
              <input type="checkbox" checked={design.show_logo ?? true} onChange={(e) => change({ show_logo: e.target.checked })} />
              {t('studio.showLogo')}
            </label>
          </div>
          <div className="flex flex-wrap gap-2 border-t border-[var(--color-line)] pt-3">
            <Button loading={save.isPending} disabled={!name.trim() || !written} onClick={() => save.mutate()} data-testid="save-email-template">{t('common.save')}</Button>
            <Button variant="outline" loading={test.isPending} disabled={!written} onClick={() => test.mutate()} icon={<Send className="size-4" />} data-testid="test-email-template">{t('studio.test')}</Button>
            {template && (
              <>
                <Button variant="ghost" onClick={() => toggle.mutate()}>{template.is_active ? t('files.pause') : t('files.resume')}</Button>
                <Button variant="ghost" size="icon" aria-label={t('common.delete')} onClick={() => { if (window.confirm(t('studio.confirmDelete'))) remove.mutate() }} icon={<Trash2 className="size-4" />} />
              </>
            )}
          </div>
        </CardBody>
      </Card>

      <Card>
        <CardBody className="space-y-2">
          <p className="t-caption">{t('studio.previewNote')}</p>
          <p className="t-small font-semibold" data-testid="email-preview-subject">{preview.data?.subject}</p>
          <iframe title={t('studio.preview')} sandbox="" srcDoc={preview.data?.html ?? ''} className="h-[34rem] w-full rounded-[var(--radius-card)] border border-[var(--color-line)] bg-white" data-testid="email-preview" />
        </CardBody>
      </Card>
    </div>
  )
}
