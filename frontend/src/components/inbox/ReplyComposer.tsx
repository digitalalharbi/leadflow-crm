import { useEffect, useMemo, useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Clock, ExternalLink, Send, TriangleAlert } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { OptionChips } from '@/components/boards/FilterChips'
import { DraftReplyButton } from '@/components/ai/DraftReplyButton'
import { Button, Input, Textarea } from '@/components/ui'
import { sendLeadEmail } from '@/features/email'
import { fetchMessageTemplates, fetchWhatsappCapability, sendLeadMessage } from '@/features/conversations'
import { previewDraft, type InboxChannel } from '@/features/inbox'
import { preflightSend } from '@/features/sendSafety'
import { SendChecks } from '@/components/inbox/SendChecks'
import { useApiError } from '@/hooks/useApiError'
import { whatsappLink } from '@/lib/format'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'
import type { Lead } from '@/types/api'

type When = 'now' | 'hour' | 'tomorrow'
const WHEN: When[] = ['now', 'hour', 'tomorrow']

function sendAtOf(when: When): string | undefined {
  if (when === 'now') return undefined
  const at = new Date()
  if (when === 'hour') at.setHours(at.getHours() + 1)
  else { at.setDate(at.getDate() + 1); at.setHours(9, 0, 0, 0) }
  return at.toISOString()
}

const HAS_PLACEHOLDER = /\{\{/

/** The same text after a short pause in typing, so a preview is asked for once per thought and not once per key. */
function useSettled(value: string, ms = 350): string {
  const [settled, setSettled] = useState(value)
  useEffect(() => {
    const id = window.setTimeout(() => setSettled(value), ms)
    return () => window.clearTimeout(id)
  }, [value, ms])
  return settled
}

/**
 * The one place a reply is written, whichever channel it leaves by.
 *
 * Channel and template are chips. What is typed may carry placeholders; beneath it the customer's version is
 * shown exactly as the server fills it for this person, and anything that had nothing to fill it is named. Sending
 * waits for that preview to match the text, and the server fills the text again on the way out, so a placeholder
 * can never reach a customer. Sending goes through the same endpoints and permission checks as the lead's own page.
 */
export function ReplyComposer({ lead, channel, onChannel, autoTemplates = false }: {
  lead: Lead
  channel: InboxChannel
  onChannel: (channel: InboxChannel) => void
  /** Opens with the template chips in view and focus on them: the "template" tap on a card. */
  autoTemplates?: boolean
}) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [body, setBody] = useState('')
  const [subject, setSubject] = useState('')
  const [templateId, setTemplateId] = useState('')
  const [when, setWhen] = useState<When>('now')
  const templatesRef = useRef<HTMLDivElement>(null)

  useEffect(() => {
    if (autoTemplates) templatesRef.current?.scrollIntoView?.({ block: 'nearest' })
  }, [autoTemplates])

  const whatsapp = useQuery({ queryKey: ['whatsapp-capability'], queryFn: fetchWhatsappCapability, staleTime: 5 * 60_000 })
  const templates = useQuery({ queryKey: ['message-templates', channel], queryFn: () => fetchMessageTemplates(false, channel) })

  const optedOut = channel === 'whatsapp' ? Boolean(lead.whatsapp_opt_out_at) : Boolean(lead.email_opt_out_at)
  const noAddress = channel === 'whatsapp' ? !lead.whatsapp && !lead.phone : !lead.email
  const bounced = channel === 'email' && Boolean(lead.email_bounced_at)
  const blocked = optedOut || noAddress || bounced
  const canSend = !blocked && (channel === 'email' || Boolean(whatsapp.data?.can_send))

  const settled = useSettled(body)
  const needsServer = HAS_PLACEHOLDER.test(body)
  const preview = useQuery({
    queryKey: ['inbox-preview', lead.id, settled],
    queryFn: () => previewDraft(lead.id, settled),
    enabled: needsServer && HAS_PLACEHOLDER.test(settled),
    staleTime: 60_000,
  })
  // What the customer would read: the typed text itself when it has no placeholders, else the server's filling of it.
  const seen = !needsServer ? body : preview.data && settled === body ? preview.data.body : null
  const dropped = needsServer && settled === body ? (preview.data?.dropped ?? []) : []

  const subjectSettled = useSettled(subject)
  const chosenTemplate = useMemo(() => templates.data?.templates.find((item) => item.id === templateId), [templates.data, templateId])
  // What the server will say about this send, read ahead of the press and again whenever what is written or its time changes.
  const savedAsWritten = Boolean(chosenTemplate) && settled === chosenTemplate?.body
  const checks = useQuery({
    queryKey: ['send-preflight', lead.id, channel, settled, subjectSettled, savedAsWritten ? templateId : '', when],
    queryFn: () => preflightSend(lead.id, { channel, body: settled || undefined, subject: subjectSettled || undefined, template_uuid: savedAsWritten ? templateId : undefined, scheduled_for: sendAtOf(when) }),
    enabled: !blocked,
    placeholderData: (previous) => previous,
    staleTime: 10_000,
  })
  const refused = checks.data ? !checks.data.can_send : false

  const chosen = chosenTemplate
  // A saved message left as written goes by its id (outside the 24h window WhatsApp needs the approved template).
  const asSaved = Boolean(chosen) && body === chosen?.body && (channel === 'whatsapp' || subject === (chosen?.subject ?? ''))

  const chooseChannel = (next: InboxChannel) => {
    if (next === channel) return
    // A saved message belongs to one channel; typed words travel with the person.
    setTemplateId('')
    onChannel(next)
  }

  const chooseTemplate = (id: string) => {
    if (id === templateId) {
      setTemplateId('')
      return
    }
    setTemplateId(id)
    const template = templates.data?.templates.find((item) => item.id === id)
    if (template) {
      setBody(template.body)
      setSubject(template.subject ?? '')
    }
  }

  const send = useMutation({
    mutationFn: () => {
      const scheduled_for = sendAtOf(when)
      return channel === 'whatsapp'
        ? sendLeadMessage(lead.id, { body: asSaved ? undefined : body, template_uuid: asSaved ? templateId : undefined, scheduled_for })
        : sendLeadEmail(lead.id, { subject: subject || undefined, body: asSaved ? undefined : body, template_uuid: asSaved ? templateId : undefined, scheduled_for })
    },
    onSuccess: (result) => {
      setBody('')
      setSubject('')
      setTemplateId('')
      setWhen('now')
      for (const key of ['lead-messages', 'lead', 'inbox', 'inbox-counts']) void queryClient.invalidateQueries({ queryKey: [key] })

      if ('message' in result && result.message.status === 'failed') toast(result.message.failure_reason ?? t('whatsapp.status.failed'), 'error')
      else toast(t(channel === 'email' ? 'email.queued' : 'inbox.reply.sent'), 'success')
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  const empty = body.trim() === '' && !asSaved
  const waitingForPreview = needsServer && seen === null
  const ready = canSend && !empty && !waitingForPreview && !refused && (channel === 'whatsapp' || subject.trim() !== '')
  const options = (templates.data?.templates ?? []).map((template) => ({ key: template.id, label: template.name }))

  return (
    <div className="space-y-2.5" data-testid="reply-composer">
      <div className="flex flex-wrap items-center gap-2">
        <OptionChips
          label={t('inbox.reply.channel')}
          testId="reply-channel"
          value={channel}
          onChange={(key) => chooseChannel(key as InboxChannel)}
          options={[{ key: 'whatsapp', label: t('inbox.channel_whatsapp') }, { key: 'email', label: t('inbox.channel_email') }]}
        />
        {optedOut && <span className="inline-flex items-center gap-1 rounded-full bg-[var(--status-warn-bg)] px-2 py-0.5 text-[0.8125rem] font-medium text-[var(--status-warn-ink)]" data-testid="reply-opted-out" title={t(channel === 'whatsapp' ? 'whatsapp.optedOut' : 'email.optedOut')}><TriangleAlert className="size-3.5" aria-hidden />{t('inbox.reply.optedOut')}</span>}
        {!optedOut && noAddress && <span className="rounded-full bg-[var(--status-warn-bg)] px-2 py-0.5 text-[0.8125rem] font-medium text-[var(--status-warn-ink)]" data-testid="reply-no-address">{t('inbox.reply.noAddress')}</span>}
        {bounced && <span className="rounded-full bg-[var(--status-warn-bg)] px-2 py-0.5 text-[0.8125rem] font-medium text-[var(--status-warn-ink)]" title={t('email.bounced')}>{t('inbox.reply.bounced')}</span>}
      </div>

      <div ref={templatesRef} data-testid="reply-templates-row">
        {options.length > 0 ? (
          <OptionChips label={t('whatsapp.templates')} testId="reply-template" value={templateId} onChange={chooseTemplate} options={options} />
        ) : (
          <span className="t-caption" data-testid="reply-no-templates">—</span>
        )}
      </div>

      {channel === 'email' && (
        <Input value={subject} disabled={blocked} placeholder={t('email.subject')} aria-label={t('email.subject')} data-testid="reply-subject" onChange={(e) => setSubject(e.target.value)} />
      )}

      <Textarea
        rows={3}
        value={body}
        disabled={blocked}
        placeholder={t('whatsapp.messagePlaceholder')}
        aria-label={t('inbox.reply.write')}
        data-testid="reply-body"
        onChange={(e) => setBody(e.target.value)}
      />

      {!blocked && <SendChecks result={checks.data} />}

      {needsServer && (
        <div className="space-y-1.5 rounded-[var(--radius-card)] bg-[var(--brand-soft)] px-3 py-2" data-testid="reply-preview">
          <p className="whitespace-pre-wrap break-words text-[0.9375rem] text-[var(--color-ink)]" data-testid="reply-preview-text">{seen ?? '…'}</p>
          {dropped.length > 0 && (
            <div className="flex flex-wrap items-center gap-1" data-testid="reply-dropped">
              <TriangleAlert className="size-3.5 text-[var(--status-warn-ink)]" aria-hidden />
              {dropped.map((name) => (
                <span key={name} className="rounded-full bg-[var(--status-warn-bg)] px-2 py-0.5 text-[0.75rem] font-semibold text-[var(--status-warn-ink)]" title={t('inbox.reply.dropped')} data-testid={`reply-dropped-${name}`}>
                  {t(`templates.variable.${name}`, { defaultValue: name })}
                </span>
              ))}
            </div>
          )}
        </div>
      )}

      <div className="flex flex-wrap items-center gap-2">
        {canSend && (
          <span className="inline-flex items-center gap-1" data-testid="reply-when">
            <Clock className="size-4 text-[var(--color-ink-subtle)]" aria-hidden />
            <OptionChips label={t('whatsapp.when')} testId="reply-when-chips" value={when} onChange={(key) => setWhen(key as When)} options={WHEN.map((key) => ({ key, label: t(`whatsapp.when_${key}`) }))} />
          </span>
        )}
        <span className="ms-auto flex items-center gap-2">
          {!blocked && <DraftReplyButton leadId={lead.id} channel={channel} onDraft={(text) => { setTemplateId(''); setBody(text) }} />}
          {canSend ? (
            <Button onClick={() => send.mutate()} loading={send.isPending} disabled={!ready} data-testid="reply-send">
              {when === 'now' ? <Send className="size-4" /> : <Clock className="size-4" />}
              {when === 'now' ? t('whatsapp.sendVia') : t('whatsapp.schedule')}
            </Button>
          ) : channel === 'whatsapp' && !blocked ? (
            // No connected account: hand the person to WhatsApp with the message ready, as before.
            <a href={whatsappLink(lead.whatsapp, seen ?? body) ?? undefined} target="_blank" rel="noreferrer" className={cn(!lead.whatsapp && 'pointer-events-none opacity-50')}>
              <Button variant="secondary" disabled={!lead.whatsapp} data-testid="reply-open-whatsapp"><ExternalLink className="size-4" />{t('whatsapp.openWhatsapp')}</Button>
            </a>
          ) : null}
        </span>
      </div>
    </div>
  )
}
