import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { ChevronDown } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Card, CardBody } from '@/components/ui'
import { fetchLeadRegistrations, type LeadRegistration } from '@/features/leads'
import { formatDateTime } from '@/lib/format'

/**
 * One person, several registrations: each time they filled a form is a record of its own (when, form, campaign, ad, what they
 * answered), newest first, the oldest marked as the first touch. Nothing is merged by name; a second registration only joins
 * the person through the phone number. Absent when there is only the one registration the lead card already shows.
 */
export function RegistrationsCard({ leadId, leadName, leadPhone }: { leadId: string; leadName?: string; leadPhone?: string | null }) {
  const { t, i18n } = useTranslation()
  const { data } = useQuery({ queryKey: ['lead-registrations', leadId], queryFn: () => fetchLeadRegistrations(leadId), staleTime: 60_000 })

  if (!data || data.length < 2) return null

  return (
    <Card data-testid="registrations">
      <CardBody className="space-y-2">
        <h3 className="text-[1rem] font-bold">{t('registrations.title', { count: data.length })}</h3>
        <ol className="space-y-1.5">
          {data.map((r, i) => <Row key={`${r.received_at}-${i}`} r={r} tag={i === 0 ? 'last' : i === data.length - 1 ? 'first' : null} lang={i18n.language} leadName={leadName} leadPhone={leadPhone} />)}
        </ol>
      </CardBody>
    </Card>
  )
}

function Row({ r, tag, lang, leadName, leadPhone }: { r: LeadRegistration; tag: 'first' | 'last' | null; lang: string; leadName?: string; leadPhone?: string | null }) {
  const { t } = useTranslation()
  const [open, setOpen] = useState(false)
  // Only what differs from the lead's own record: another spelling of the name, another way of writing the number.
  const otherName = r.written_as?.name && r.written_as.name !== leadName ? r.written_as.name : null
  const otherPhone = r.written_as?.phone && r.written_as.phone !== leadPhone ? r.written_as.phone : null
  const path = [r.campaign, r.adset, r.ad, r.form].filter(Boolean).join(' › ')

  return (
    <li className="rounded-[var(--radius-control)] bg-[var(--color-surface-sunken)] px-3 py-2" data-testid="registration">
      <button type="button" className="flex w-full items-center gap-2 text-start" onClick={() => setOpen((v) => !v)} aria-expanded={open} disabled={r.answers.length === 0}>
        <span className="min-w-0 flex-1">
          <span className="block truncate text-[0.9375rem] font-semibold" title={path}>{path || t('registrations.noPath')}</span>
          <span className="block text-[0.8125rem] text-[var(--color-ink-muted)]">
            {r.received_at ? formatDateTime(r.received_at, lang) : '—'}
            {tag && <> · {t(`registrations.${tag}`)}</>}
            {r.was_duplicate && <> · {t('registrations.repeat')}</>}
          </span>
          {(otherName || otherPhone) && (
            <span className="block truncate text-[0.8125rem] text-[var(--color-ink-muted)]" data-testid="registration-written">
              {t('registrations.wroteAs')}: {[otherName, otherPhone].filter(Boolean).join(' · ')}
            </span>
          )}
        </span>
        {r.answers.length > 0 && <ChevronDown className={`size-4 shrink-0 transition-transform ${open ? 'rotate-180' : ''}`} aria-hidden />}
      </button>
      {open && (
        <ul className="mt-1.5 flex flex-wrap gap-1.5" data-testid="registration-answers">
          {r.answers.slice(0, 12).map((a) => (
            <li key={a.field} className="max-w-full truncate rounded-full bg-[var(--color-surface)] px-2 py-0.5 text-[0.8125rem]" title={`${a.field}: ${a.value}`}>{a.value}</li>
          ))}
        </ul>
      )}
    </li>
  )
}
