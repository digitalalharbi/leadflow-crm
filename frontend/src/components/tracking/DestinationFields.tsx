import { useEffect, useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { Check, ShieldCheck } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Button, Input } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { Hint } from '@/components/boards/Hint'
import { approveHost, DESTINATION_TYPES, type DestinationType } from '@/features/tracking'
import { cn } from '@/lib/cn'

export interface DestinationDraft {
  dtype: DestinationType
  landing_form_id: string
  destination_url: string
  wa_number: string
  wa_text: string
}

export const BLANK_DESTINATION: DestinationDraft = { dtype: 'landing_page', landing_form_id: '', destination_url: '', wa_number: '', wa_text: '' }

/** What the server wants to be told, for a draft: the type decides which of the fields count. */
export function destinationInput(d: DestinationDraft) {
  return {
    destination_type: d.dtype,
    landing_form_id: d.dtype === 'landing_page' || d.dtype === 'form' ? d.landing_form_id || null : null,
    destination_url: d.dtype === 'web' ? d.destination_url.trim() : null,
    whatsapp_number: d.dtype === 'whatsapp' ? d.wa_number.trim() : null,
    whatsapp_text: d.dtype === 'whatsapp' ? d.wa_text.trim() || null : null,
  }
}

/** The first thing wrong with a draft, or null. */
export function destinationProblem(d: DestinationDraft): string | null {
  if (d.dtype === 'whatsapp') return /^\+?[\d\s-]{8,16}$/.test(d.wa_number.trim()) ? null : 'number'
  if (d.dtype === 'web') return /^https?:\/\/[^\s]+\.[^\s]+/i.test(d.destination_url.trim()) ? null : 'url'

  return d.landing_form_id === '' ? 'form' : null
}

/** The host an approval-needed error names ("approve_host:shop.example"), or null for any other message. */
export const hostToApprove = (message: string | null | undefined) => (message?.startsWith('approve_host:') ? message.slice('approve_host:'.length) : null)

interface FormOption { id: string; name: string; status: string }

/**
 * Where the link sends people, in the four ways the server allows: a WhatsApp chat (built from a number, with a short reference
 * it adds itself), a landing page, a Mohtam form, or a web address on an approved host. A host that is not approved yet is one press
 * away from approved, with the host named — never a silent failure.
 */
export function DestinationFields({ value, onChange, forms, hostError, onApproved, locked }: {
  value: DestinationDraft
  onChange: (next: DestinationDraft) => void
  forms: FormOption[] | undefined
  hostError?: string | null
  onApproved?: () => void
  locked?: boolean
}) {
  const { t } = useTranslation()
  const set = <K extends keyof DestinationDraft>(key: K, v: DestinationDraft[K]) => onChange({ ...value, [key]: v })
  const pending = hostToApprove(hostError)
  const [approvedHost, setApprovedHost] = useState<string | null>(null)
  const approve = useMutation({ mutationFn: (host: string) => approveHost(host), onSuccess: (_, host) => { setApprovedHost(host); onApproved?.() } })

  useEffect(() => setApprovedHost(null), [value.destination_url])

  const pages = (forms ?? []).filter((f) => f.status !== 'archived')

  return (
    <section className={cn('space-y-4', locked && 'pointer-events-none opacity-60')} data-testid="destination-fields">
      <div>
        <span className="t-caption mb-1 block">{t('linkCentre.typeTitle')}</span>
        <OptionChips label={t('linkCentre.typeTitle')} testId="dest-type" value={value.dtype} onChange={(k) => set('dtype', k as DestinationType)} options={DESTINATION_TYPES.map((k) => ({ key: k, label: t(`linkCentre.type.${k}`) }))} />
      </div>

      {value.dtype === 'whatsapp' && (
        <div className="space-y-3" data-testid="dest-whatsapp">
          <Input label={t('linkCentre.wa.number')} dir="ltr" inputMode="tel" placeholder="05XXXXXXXX" value={value.wa_number} onChange={(e) => set('wa_number', e.target.value)} data-testid="dest-wa-number" />
          <Input label={t('linkCentre.wa.text')} placeholder={t('linkCentre.wa.textPlaceholder')} value={value.wa_text} onChange={(e) => set('wa_text', e.target.value)} data-testid="dest-wa-text" />
          <p className="flex items-center gap-1 t-caption text-[var(--color-ink-subtle)]"><ShieldCheck className="size-4" aria-hidden />{t('linkCentre.wa.ref')}<Hint text={t('linkCentre.wa.refTip')} /></p>
        </div>
      )}

      {(value.dtype === 'landing_page' || value.dtype === 'form') && (
        <div data-testid="dest-form">
          <span className="t-caption mb-1 block">{t(value.dtype === 'form' ? 'linkCentre.pickForm' : 'linkCentre.pickPage')}</span>
          {pages.length === 0 ? <p className="t-caption text-[var(--color-ink-subtle)]">{t('linkCentre.noPages')}</p> : (
            <OptionChips label={t('linkCentre.pickPage')} testId="dest-form-pick" value={value.landing_form_id} onChange={(k) => set('landing_form_id', k)}
              options={pages.map((f) => ({ key: f.id, label: f.status === 'draft' ? `${f.name} ·  ${t('hub.forms.status.draft')}` : f.name }))} />
          )}
        </div>
      )}

      {value.dtype === 'web' && (
        <div className="space-y-2" data-testid="dest-web">
          <Input label={t('linkCentre.web.url')} dir="ltr" placeholder="https://" value={value.destination_url} onChange={(e) => set('destination_url', e.target.value)} data-testid="dest-url" />
          {pending && !approvedHost && (
            <Button size="sm" variant="secondary" icon={<ShieldCheck className="size-4" />} loading={approve.isPending} onClick={() => approve.mutate(pending)} data-testid="dest-approve">{t('linkCentre.host.approve', { host: pending })}</Button>
          )}
          {approvedHost && <p className="flex items-center gap-1 text-[0.875rem] font-semibold text-[var(--color-success)]" data-testid="dest-approved"><Check className="size-4" aria-hidden />{t('linkCentre.host.approved')} · {approvedHost}</p>}
          {!pending && <p className="flex items-center gap-1 t-caption text-[var(--color-ink-subtle)]"><ShieldCheck className="size-4" aria-hidden /><Hint text={t('linkCentre.web.approveTip')} /></p>}
        </div>
      )}
    </section>
  )
}
