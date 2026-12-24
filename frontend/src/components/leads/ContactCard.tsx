import { Bot, MessageCircleOff, UserRound } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody, CardHeader } from '@/components/ui'
import type { LeadContactSummary } from '@/features/leads'
import { formatRelative } from '@/lib/format'

/**
 * Who tried, who answered, and what the system sent on its own.
 *
 * The two counts are shown apart on purpose: an automatic message is never a person reaching the customer, so it
 * never makes the first row green. An absent moment shows a dash, not a zero.
 */
export function ContactCard({ contact }: { contact: LeadContactSummary }) {
  const { t, i18n } = useTranslation()
  const when = (iso: string | null) => (iso ? formatRelative(iso, i18n.language) : '—')

  return (
    <Card data-testid="contact-card">
      <CardHeader title={t('contactCard.title')} />
      <CardBody className="space-y-2">
        <dl className="grid grid-cols-[auto_1fr] items-baseline gap-x-3 gap-y-1.5 text-[0.9375rem]">
          <dt className="flex items-center gap-1.5 text-[var(--color-ink-muted)]"><UserRound className="size-4" aria-hidden />{t('contactCard.people')}</dt>
          <dd className="text-end font-semibold" data-testid="contact-human">{contact.human_attempts}</dd>
          <dt className="text-[var(--color-ink-muted)]">{t('contactCard.firstAttempt')}</dt>
          <dd className="text-end" data-testid="contact-first-attempt">{when(contact.first_attempt_at)}</dd>
          <dt className="text-[var(--color-ink-muted)]">{t('contactCard.reached')}</dt>
          <dd className="text-end" data-testid="contact-first-reached">{when(contact.first_reached_at)}</dd>
          <dt className="text-[var(--color-ink-muted)]">{t('contactCard.last')}</dt>
          <dd className="truncate text-end" title={contact.last_attempt?.by ?? undefined} data-testid="contact-last">
            {contact.last_attempt ? `${t(`contactCard.outcome.${contact.last_attempt.outcome}`)} · ${when(contact.last_attempt.at)}` : '—'}
          </dd>
          <dt className="text-[var(--color-ink-muted)]">{t('contactCard.reply')}</dt>
          <dd className="text-end">{when(contact.last_inbound_at)}</dd>
          <dt className="flex items-center gap-1.5 text-[var(--color-ink-muted)]"><Bot className="size-4" aria-hidden />{t('contactCard.auto')}</dt>
          <dd className="text-end" data-testid="contact-auto">{contact.automatic_messages}</dd>
        </dl>
        {(!contact.consent.whatsapp || !contact.consent.email) && (
          <p className="flex items-center gap-1.5 text-[0.875rem] text-[var(--color-warning)]" data-testid="contact-consent">
            <MessageCircleOff className="size-4 shrink-0" aria-hidden />
            {[!contact.consent.whatsapp && t('contactCard.noWhatsapp'), !contact.consent.email && t('contactCard.noEmail')].filter(Boolean).join(' · ')}
          </p>
        )}
      </CardBody>
    </Card>
  )
}
