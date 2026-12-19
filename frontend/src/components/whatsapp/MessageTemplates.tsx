import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Pencil, Plus, Trash2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import {
  Badge, Button, buttonClasses, Card, CardBody, CardHeader, Drawer, Input, Skeleton, Textarea,
} from '@/components/ui'
import { ChoiceChips } from '@/components/messaging/ChoiceChips'
import { ApprovalSteps } from '@/components/messaging/ApprovalSteps'
import { PhoneFrame } from '@/components/messaging/PhoneFrame'
import { previewWhatsapp } from '@/features/messaging'
import {
  createMessageTemplate, deleteMessageTemplate, fetchMessageTemplates,
  updateMessageTemplate, type TemplatePayload,
} from '@/features/conversations'
import type { MessageTemplate } from '@/types/api'
import { fetchProjects } from '@/features/leads'

/**
 * The messages a workspace sends, and which of them may open a conversation.
 *
 * Meta lets a business message a customer freely for a day after the customer
 * last wrote, and after that only with a template it registered and had
 * approved in advance. Everything that sends on a workspace's behalf — a rep's
 * button, a rule — has to know which of its messages are the second kind, and
 * until now there was nowhere to say so: the screen that would have said it did
 * not exist, so a rule could only ever reach somebody who had already replied.
 *
 * Registering the twin is optional per message. Most of a workspace's messages
 * answer people and never need one.
 */
export function MessageTemplates() {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [editing, setEditing] = useState<MessageTemplate | 'new' | null>(null)

  const { data, isLoading } = useQuery({
    queryKey: ['message-templates', 'all'],
    queryFn: () => fetchMessageTemplates(true),
  })

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['message-templates'] })
  }

  const toggle = useMutation({
    mutationFn: (template: MessageTemplate) =>
      updateMessageTemplate(template.id, { is_active: !template.is_active }),
    onSuccess: refresh,
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const remove = useMutation({
    mutationFn: (id: string) => deleteMessageTemplate(id),
    onSuccess: refresh,
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (isLoading) return <Skeleton className="h-32" />

  const templates = data?.templates ?? []

  return (
    <Card>
      <CardHeader
        title={t('templates.title')}
        description={t('templates.hint')}
        action={
          <span className="flex items-center gap-2">
            <Link to="/emails?tab=library" className={buttonClasses('ghost', 'sm')} data-testid="open-library">{t('messaging.library.title')}</Link>
            <Button
              size="sm"
              variant="outline"
              icon={<Plus className="size-4" />}
              onClick={() => setEditing('new')}
              data-testid="new-template"
            >
              {t('templates.add')}
            </Button>
          </span>
        }
      />
      <CardBody>
        <ul className="space-y-2" data-testid="message-templates">
          {templates.map((template) => (
            <li
              key={template.id}
              className="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--color-line)] pb-2 last:border-0 last:pb-0"
            >
              <span className="min-w-0">
                <span className="t-small block truncate font-medium" title={template.name}>{template.name}</span>
                <span className="t-caption line-clamp-1 block">{template.body}</span>
                {template.meta_template_name && <span className="mt-1 block"><ApprovalSteps template={template} /></span>}
              </span>

              <span className="flex items-center gap-2">
                {/*
                  In words, because the difference is not cosmetic: one of these
                  can reach a cold lead and the other will be refused.
                */}
                {template.purpose && (
                  <Badge tone="info">{t(`templates.purpose.${template.purpose}`)}{template.project_name ? ` · ${template.project_name}` : ''}</Badge>
                )}
                {(template.used_by_rules?.length ?? 0) > 0 && (
                  <span title={template.used_by_rules!.join('، ')}><Badge tone="neutral">{t('messaging.usedBy', { n: template.used_by_rules!.length })}</Badge></span>
                )}
                {template.can_start_conversation ? (
                  <Badge tone="success">{t('templates.canStart')}</Badge>
                ) : (
                  <Badge tone="neutral">{t('templates.replyOnly')}</Badge>
                )}

                <Button
                  size="sm"
                  variant={template.is_active ? 'outline' : 'secondary'}
                  onClick={() => toggle.mutate(template)}
                >
                  {template.is_active ? t('files.pause') : t('files.resume')}
                </Button>
                <Button
                  size="icon"
                  variant="ghost"
                  aria-label={t('common.edit')}
                  onClick={() => setEditing(template)}
                  icon={<Pencil className="size-4" />}
                  data-testid={`edit-template-${template.id}`}
                />
                <Button
                  size="icon"
                  variant="ghost"
                  aria-label={t('common.delete')}
                  onClick={() => remove.mutate(template.id)}
                  icon={<Trash2 className="size-4" />}
                />
              </span>
            </li>
          ))}
        </ul>
      </CardBody>

      {editing && (
        <TemplateDrawer
          template={editing === 'new' ? null : editing}
          variables={data?.variables ?? ['name', 'agent', 'company', 'project']}
          onClose={() => setEditing(null)}
          onSaved={() => {
            setEditing(null)
            refresh()
          }}
        />
      )}
    </Card>
  )
}

function TemplateDrawer({
  template,
  variables,
  onClose,
  onSaved,
}: {
  template: MessageTemplate | null
  variables: string[]
  onClose: () => void
  onSaved: () => void
}) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [name, setName] = useState(template?.name ?? '')
  const [body, setBody] = useState(template?.body ?? '')
  const [metaName, setMetaName] = useState(template?.meta_template_name ?? '')
  const [metaLanguage, setMetaLanguage] = useState(template?.meta_language ?? 'ar')
  const [parameters, setParameters] = useState<string[]>(template?.meta_parameters ?? [])
  // Who it is for. Each one narrows; empty is "anyone".
  const [purpose, setPurpose] = useState(template?.purpose ?? '')
  const [projectId, setProjectId] = useState(template?.project_id ?? '')
  const [language, setLanguage] = useState(template?.language ?? '')
  const [stage, setStage] = useState(template?.stage ?? '')
  const [audience, setAudience] = useState(template?.audience ?? '')
  const { data: projects } = useQuery({ queryKey: ['projects-list'], queryFn: fetchProjects })

  const save = useMutation({
    mutationFn: () => {
      const payload: TemplatePayload = {
        name,
        body,
        // Cleared together or not at all: a language and a parameter list with
        // no template name between them is a row that looks registered and is
        // not.
        meta_template_name: metaName.trim() || null,
        meta_language: metaName.trim() ? metaLanguage : null,
        meta_parameters: metaName.trim() ? parameters : null,
        purpose: purpose || null,
        project_id: projectId || null,
        language: language || null,
        stage: stage || null,
        audience: audience || null,
      }

      return template ? updateMessageTemplate(template.id, payload) : createMessageTemplate(payload)
    },
    onSuccess: () => {
      toast(t('templates.saved'), 'success')
      onSaved()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <Drawer
      open
      onClose={onClose}
      testId="template-drawer"
      title={template ? t('templates.edit') : t('templates.add')}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>{t('common.cancel')}</Button>
          <Button
            loading={save.isPending}
            disabled={!name.trim() || !body.trim()}
            onClick={() => save.mutate()}
            data-testid="save-template"
          >
            {t('common.save')}
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        <Input label={t('templates.name')} value={name} onChange={(e) => setName(e.target.value)} />

        <Textarea
          label={t('templates.body')}
          rows={5}
          value={body}
          onChange={(e) => setBody(e.target.value)}
        />
        <PhonePreview body={body} />
        <p className="t-caption">
          {t('templates.variables')}{' '}
          {variables.map((variable) => (
            <code key={variable} className="me-1.5" dir="ltr">{`{{${variable}}}`}</code>
          ))}
        </p>

        {/*
          Who this is for. A journey asks for "the welcome" and each lead gets
          the one written for its project, language, stage and kind of buyer.
        */}
        <fieldset className="space-y-3 rounded-[var(--radius-card)] border border-[var(--color-line)] p-3" data-testid="template-targeting">
          <legend className="t-small px-1 font-medium">{t('templates.target.title')}</legend>
          <TargetRow label={t('templates.target.purpose')}>
            <ChoiceChips label={t('templates.target.purpose')} tone="soft" testId="template-purpose" value={purpose} onChange={setPurpose}
              options={[{ key: '', label: t('templates.target.none') }, ...PURPOSES.map((key) => ({ key, label: t(`templates.purpose.${key}`, { defaultValue: key }) }))]} />
          </TargetRow>
          <TargetRow label={t('templates.target.project')}>
            <ChoiceChips label={t('templates.target.project')} tone="soft" testId="template-project" value={projectId} onChange={setProjectId}
              options={[{ key: '', label: t('templates.target.any') }, ...(projects ?? []).map((project) => ({ key: project.id, label: project.name, title: project.name }))]} />
          </TargetRow>
          <TargetRow label={t('templates.target.language')}>
            <ChoiceChips label={t('templates.target.language')} tone="soft" value={language} onChange={setLanguage}
              options={[{ key: '', label: t('templates.target.any') }, { key: 'ar', label: t('files.arabic') }, { key: 'en', label: t('files.english') }]} />
          </TargetRow>
          <TargetRow label={t('templates.target.stage')}>
            <ChoiceChips label={t('templates.target.stage')} tone="soft" value={stage} onChange={setStage}
              options={[{ key: '', label: t('templates.target.any') }, ...['new', 'contacted', 'replied', 'qualified', 'appointment', 'negotiation'].map((key) => ({ key, label: t(`status.${key}`, { defaultValue: key }) }))]} />
          </TargetRow>
          <TargetRow label={t('templates.target.audience')}>
            <ChoiceChips label={t('templates.target.audience')} tone="soft" value={audience} onChange={setAudience}
              options={[{ key: '', label: t('templates.target.any') }, { key: 'investment', label: t('templates.audience.investment') }, { key: 'end_user', label: t('templates.audience.end_user') }]} />
          </TargetRow>
        </fieldset>

        <fieldset className="space-y-3 rounded-[var(--radius-card)] border border-[var(--color-line)] p-3">
          <legend className="t-small px-1 font-medium">{t('templates.approvedTitle')}</legend>
          <p className="t-caption">{t('templates.approvedHint')}</p>

          <Input
            label={t('templates.metaName')}
            dir="ltr"
            placeholder="investment_intro_ar"
            value={metaName}
            onChange={(e) => setMetaName(e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, ''))}
            data-testid="meta-template-name"
          />

          {metaName.trim() !== '' && (
            <>
              <TargetRow label={t('templates.metaLanguage')}>
                <ChoiceChips label={t('templates.metaLanguage')} tone="soft" value={metaLanguage} onChange={setMetaLanguage}
                  options={[{ key: 'ar', label: t('files.arabic') }, { key: 'en', label: t('files.english') }, { key: 'en_US', label: 'English (US)' }]} />
              </TargetRow>

              {/*
                In the order the template declares them. {{1}} is the first of
                these, {{2}} the second — Meta substitutes by position and has
                no idea what the variables are called.
              */}
              <div className="space-y-2">
                <p className="t-small font-medium">{t('templates.parameters')}</p>
                <div className="flex flex-wrap gap-1.5" data-testid="meta-parameters">
                  {parameters.map((parameter, index) => (
                    <button key={index} type="button" onClick={() => setParameters((current) => current.filter((_, i) => i !== index))}
                      className="inline-flex items-center gap-1 rounded-full bg-[var(--brand-soft)] px-2.5 py-1 text-[0.8125rem] font-medium text-[var(--brand-text)]" title={t('common.delete')}>
                      <span dir="ltr">{`{{${index + 1}}}`}</span>
                      {t(`templates.variable.${parameter}`, { defaultValue: parameter })}
                      <Trash2 className="size-3" aria-hidden />
                    </button>
                  ))}
                </div>
                <div className="flex flex-wrap gap-1.5">
                  {variables.map((variable) => (
                    <button key={variable} type="button" onClick={() => setParameters((current) => (current.length < 10 ? [...current, variable] : current))}
                      className="rounded-full border border-[var(--color-line)] px-2.5 py-1 text-[0.8125rem] hover:bg-[var(--color-surface-muted)]">
                      + {t(`templates.variable.${variable}`, { defaultValue: variable })}
                    </button>
                  ))}
                </div>
              </div>
            </>
          )}
        </fieldset>
      </div>
    </Drawer>
  )
}

const PURPOSES = ['welcome', 'qualification', 'reminder', 'nurture', 'appointment', 'brochure', 'won', 'lost', 'interested', 'interested_follow_up', 'visit_invite', 'final', 'post_visit', 'reactivation', 'thank_you'] as const

function TargetRow({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="space-y-1.5">
      <p className="t-caption">{label}</p>
      {children}
    </div>
  )
}

/** The message in a phone's chat, filled by the server's own renderer so a fallback or a missing value reads as the customer will see it. */
function PhonePreview({ body }: { body: string }) {
  const { t } = useTranslation()
  const [settled, setSettled] = useState(body)
  useEffect(() => {
    const timer = setTimeout(() => setSettled(body), 400)

    return () => clearTimeout(timer)
  }, [body])
  const preview = useQuery({
    queryKey: ['whatsapp-preview', settled],
    queryFn: () => previewWhatsapp(settled.trim() || '—'),
    placeholderData: (previous) => previous,
  })

  return <PhoneFrame title={t('messaging.you')} text={preview.data?.body ?? ''} testId="whatsapp-preview" />
}
