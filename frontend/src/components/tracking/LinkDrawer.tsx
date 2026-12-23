import { useEffect, useState, type ReactNode } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Copy, Trash2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { ApiError } from '@/lib/api'
import { Button, Drawer, Input, Skeleton } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { projectListQuery } from '@/features/leads'
import { CHANNELS, createLink, deleteLink, fetchLink, PLACEMENTS, updateLink, type Channel, type LinkInput, type Placement } from '@/features/tracking'
import { fetchPartners } from '@/features/partners'
import { formatRelative } from '@/lib/format'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

const BLANK: LinkInput = { name: '', channel: 'meta', kind: 'link', destination_url: '' }

/**
 * Make or open a link. New: a name, a channel, a project and where it goes — the rest is optional
 * and folded away. Existing: the numbers, the two things to copy, and the last events it recorded.
 */
export function LinkDrawer({ open, linkId, onClose, canEdit, preset }: { open: boolean; linkId: string | null; onClose: () => void; canEdit: boolean; preset?: Partial<LinkInput> }) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [form, setForm] = useState<LinkInput>(BLANK)
  // By value, not identity: a caller that builds the preset inline must not reset the form on every render.
  const presetKey = JSON.stringify(preset ?? {})
  const [error, setError] = useState<string | null>(null)

  const { data: projects } = useQuery({ ...projectListQuery, enabled: open })
  const { data: partners } = useQuery({ queryKey: ['partners-simple'], queryFn: () => fetchPartners(30), enabled: open, select: (d) => d.partners })
  const { data: detail, isLoading } = useQuery({ queryKey: ['tracking-link', linkId], queryFn: () => fetchLink(linkId!), enabled: open && linkId !== null })

  useEffect(() => {
    if (!open) return
    setError(null)
    if (linkId === null) setForm({ ...BLANK, ...(JSON.parse(presetKey) as Partial<LinkInput>) })
  }, [open, linkId, presetKey])

  useEffect(() => {
    const l = detail?.link
    if (l) setForm({ name: l.name, channel: l.channel, kind: l.kind, project_id: l.project?.id ?? null, partner_id: l.partner?.id ?? null, placement: l.placement ?? null, destination_url: l.destination_url ?? '', utm_source: l.utm.source ?? '', utm_medium: l.utm.medium ?? '', utm_campaign: l.utm.campaign ?? '', is_active: l.is_active })
  }, [detail])

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['tracking-links'] })
    void queryClient.invalidateQueries({ queryKey: ['tracking-link'] })
  }

  const clean = (): LinkInput => ({ ...form, destination_url: form.destination_url || null, project_id: form.project_id || null, partner_id: form.partner_id || null, placement: form.kind === 'qr' ? form.placement || null : null, utm_source: form.utm_source || null, utm_medium: form.utm_medium || null, utm_campaign: form.utm_campaign || null })

  const save = useMutation({
    mutationFn: () => (linkId ? updateLink(linkId, clean()) : createLink(clean())),
    onSuccess: () => {
      refresh()
      toast(t('common.saved'), 'success')
      onClose()
    },
    onError: (caught) => {
      if (caught instanceof ApiError && caught.errors) setError(Object.values(caught.errors)[0]?.[0] ?? t('errors.validation'))
      else toast(translateError(caught), 'error')
    },
  })

  const remove = useMutation({
    mutationFn: () => deleteLink(linkId!),
    onSuccess: () => {
      refresh()
      onClose()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const copy = async (text: string) => {
    try {
      await navigator.clipboard.writeText(text)
      toast(t('tracking.copied'), 'success')
    } catch {
      toast(text, 'info')
    }
  }

  const text = (key: keyof LinkInput) => ({ value: (form[key] ?? '') as string, onChange: (e: { target: { value: string } }) => setForm((f) => ({ ...f, [key]: e.target.value })) })
  const link = detail?.link

  return (
    <Drawer
      open={open}
      onClose={onClose}
      title={linkId ? t('tracking.edit') : t('tracking.new')}
      testId="link-drawer"
      size="lg"
      footer={
        canEdit ? (
          <>
            {linkId && <Button variant="ghost" icon={<Trash2 className="size-4" />} loading={remove.isPending} onClick={() => remove.mutate()} data-testid="delete-link">{t('common.delete')}</Button>}
            <Button onClick={() => save.mutate()} loading={save.isPending} disabled={!form.name} data-testid="save-link">{t('common.save')}</Button>
          </>
        ) : undefined
      }
    >
      {linkId && isLoading ? <Skeleton className="h-40" /> : (
        <div className="space-y-5">
          {link && detail && (
            <section className="space-y-2" data-testid="link-embed">
              <div className="flex items-center gap-2">
                <code className="min-w-0 flex-1 truncate rounded-lg bg-[var(--color-surface-muted)] px-3 py-1.5 text-[0.875rem]" dir="ltr">{detail.embed.link}</code>
                <Button size="sm" variant="outline" icon={<Copy className="size-4" />} onClick={() => void copy(detail.embed.link)} data-testid="copy-embed-link">{t('tracking.copy')}</Button>
              </div>
              <div className="flex items-center gap-2">
                <code className="min-w-0 flex-1 truncate rounded-lg bg-[var(--color-surface-muted)] px-3 py-1.5 text-[0.875rem]" dir="ltr">{detail.embed.script}</code>
                <Button size="sm" variant="outline" icon={<Copy className="size-4" />} onClick={() => void copy(detail.embed.script)} data-testid="copy-embed-script">{t('tracking.script')}</Button>
              </div>
            </section>
          )}

          <div className="grid gap-4 sm:grid-cols-2" data-testid="link-form">
            <Input label={t('tracking.name')} data-testid="link-name" {...text('name')} disabled={!canEdit} />
            <ChipField label={t('tracking.channel')} locked={!canEdit}>
              <OptionChips label={t('tracking.channel')} testId="link-channel" value={form.channel ?? 'other'} onChange={(k) => setForm((f) => ({ ...f, channel: k as Channel }))} options={CHANNELS.map((c) => ({ key: c, label: t(`tracking.channels.${c}`) }))} />
            </ChipField>
            <ChipField label={t('tracking.project')} locked={!canEdit}>
              <OptionChips label={t('tracking.project')} testId="link-project" value={form.project_id ?? ''} onChange={(k) => setForm((f) => ({ ...f, project_id: k || null }))} options={[{ key: '', label: '—' }, ...(projects ?? []).map((p) => ({ key: p.id, label: p.name }))]} />
            </ChipField>
            <ChipField label={t('tracking.kind')} locked={!canEdit || linkId !== null}>
              <OptionChips label={t('tracking.kind')} testId="link-kind" value={form.kind ?? 'link'} onChange={(k) => setForm((f) => ({ ...f, kind: k as 'link' | 'qr' }))} options={[{ key: 'link', label: t('tracking.kinds.link') }, { key: 'qr', label: t('tracking.kinds.qr') }]} />
            </ChipField>
            {/* A broker's, an influencer's, an agent's: whoever brings the customer by this link is credited with it. */}
            <ChipField label={t('tracking.partner')} locked={!canEdit}>
              <OptionChips label={t('tracking.partner')} testId="link-partner" value={form.partner_id ?? ''} onChange={(k) => setForm((f) => ({ ...f, partner_id: k || null }))} options={[{ key: '', label: '—' }, ...(partners ?? []).map((p) => ({ key: p.id, label: p.name }))]} />
            </ChipField>
            {/* What a QR code is printed on: a flyer for a project, a stand at an event, a billboard. */}
            {form.kind === 'qr' && (
              <ChipField label={t('tracking.placement')} locked={!canEdit}>
                <OptionChips label={t('tracking.placement')} testId="link-placement" value={form.placement ?? ''} onChange={(k) => setForm((f) => ({ ...f, placement: (k || null) as Placement | null }))} options={[{ key: '', label: '—' }, ...PLACEMENTS.map((p) => ({ key: p, label: t(`tracking.placements.${p}`) }))]} />
              </ChipField>
            )}
            <div className="sm:col-span-2">
              <Input label={t('tracking.destination')} dir="ltr" placeholder="https://" data-testid="link-destination" {...text('destination_url')} disabled={!canEdit} />
            </div>
            <Input label="utm_source" dir="ltr" {...text('utm_source')} disabled={!canEdit} />
            <Input label="utm_medium" dir="ltr" {...text('utm_medium')} disabled={!canEdit} />
            <Input label="utm_campaign" dir="ltr" {...text('utm_campaign')} disabled={!canEdit} />
            {linkId && (
              <ChipField label={t('tracking.status')} locked={!canEdit}>
                <OptionChips label={t('tracking.status')} testId="link-active" value={form.is_active === false ? '0' : '1'} onChange={(k) => setForm((f) => ({ ...f, is_active: k === '1' }))} options={[{ key: '1', label: t('tracking.live') }, { key: '0', label: t('tracking.off') }]} />
              </ChipField>
            )}
          </div>
          {error && <p role="alert" className="text-[0.9375rem] font-semibold text-[var(--color-danger)]" data-testid="link-error">{error}</p>}

          {detail && detail.recent.length > 0 && (
            <section data-testid="link-recent">
              <h4 className="mb-2 text-[1rem] font-extrabold">{t('tracking.recent')}</h4>
              <ul className="space-y-1">
                {detail.recent.slice(0, 8).map((event, i) => (
                  <li key={i} className="flex items-center justify-between gap-2 rounded-lg bg-[var(--color-surface-muted)] px-3 py-1.5 text-[0.9375rem]">
                    <span className="font-semibold">{t(`tracking.event.${event.type}`, { defaultValue: event.type })}</span>
                    <span className="text-[var(--color-ink-subtle)]">{[event.device, event.browser].filter(Boolean).join(' · ')}</span>
                    <span className="text-[var(--color-ink-subtle)]">{formatRelative(event.at, i18n.language)}</span>
                  </li>
                ))}
              </ul>
            </section>
          )}
        </div>
      )}
    </Drawer>
  )
}

/** A caption over a row of option chips; a locked field dims and takes no clicks. */
function ChipField({ label, locked, children }: { label: string; locked?: boolean; children: ReactNode }) {
  return (
    <div className={locked ? 'pointer-events-none opacity-60' : undefined} aria-disabled={locked || undefined}>
      <span className="t-caption mb-1 block">{label}</span>
      {children}
    </div>
  )
}
