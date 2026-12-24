import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Link2, Zap } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { platformColor } from '@/components/charts'
import { Button, Input } from '@/components/ui'
import { ApiError } from '@/lib/api'
import { createLink, type Channel, type TrackingLink } from '@/features/tracking'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { cn } from '@/lib/cn'
import { CHANNEL_ICON, CHANNEL_PLATFORM } from './channels'

/** The channels a marketer reaches for first; the long tail lives in the full form. */
const QUICK: Channel[] = ['meta', 'tiktok', 'snapchat', 'google', 'x', 'whatsapp', 'qr']

/**
 * One line to make a link: a name, a channel mark, where it goes. WhatsApp asks for a number, everything else for an address.
 * When the server needs more (an address on a host nobody approved yet) the full form opens with what was typed, so the
 * quick path never dead-ends and never guesses.
 */
export function QuickLink({ onMore, onMade }: { onMore: (preset: { name: string; channel: Channel }) => void; onMade: (link: TrackingLink) => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [name, setName] = useState('')
  const [channel, setChannel] = useState<Channel>('meta')
  const [target, setTarget] = useState('')
  const wa = channel === 'whatsapp'
  const valid = name.trim().length > 1 && (wa ? /^\+?[\d\s-]{8,16}$/.test(target.trim()) : /^https?:\/\/[^\s]+\.[^\s]+/i.test(target.trim()))

  const make = useMutation({
    mutationFn: () => createLink({
      name: name.trim(), channel, kind: channel === 'qr' ? 'qr' : 'link',
      ...(wa ? { destination_type: 'whatsapp' as const, whatsapp_number: target.trim() } : { destination_type: 'web' as const, destination_url: target.trim() }),
    }),
    onSuccess: ({ link }) => {
      void queryClient.invalidateQueries({ queryKey: ['tracking-links'] })
      void queryClient.invalidateQueries({ queryKey: ['tracking-centre'] })
      setName('')
      setTarget('')
      toast(t('common.saved'), 'success')
      onMade(link)
    },
    onError: (caught) => {
      const message = caught instanceof ApiError && caught.errors ? Object.values(caught.errors)[0]?.[0] : null
      if (message?.startsWith('approve_host:')) onMore({ name: name.trim(), channel })
      else toast(translateError(caught), 'error')
    },
  })

  return (
    <form
      className="grid min-w-0 gap-2 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-2.5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)_auto]"
      onSubmit={(e) => { e.preventDefault(); if (valid) make.mutate() }}
      data-testid="quick-link"
    >
      <div className="flex min-w-0 flex-col gap-1.5 lg:col-span-3">
        <div role="radiogroup" aria-label={t('tracking.channel')} className="flex min-w-0 flex-wrap items-center gap-1" data-testid="quick-channels">
          <span className="grid size-6 place-items-center rounded-full bg-[var(--brand-soft)] text-[var(--brand-text)]" aria-hidden><Zap className="size-3.5" /></span>
          {QUICK.map((c) => {
            const Icon = CHANNEL_ICON[c]
            const color = CHANNEL_PLATFORM[c] ? platformColor(CHANNEL_PLATFORM[c]) : platformColor(c)

            return (
              <button key={c} type="button" role="radio" aria-checked={channel === c} title={t(`tracking.channels.${c}`)} data-testid={`quick-channel-${c}`} onClick={() => setChannel(c)}
                className={cn('pressable inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[0.875rem] font-medium', channel === c ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}>
                <Icon className="size-3.5" aria-hidden style={channel === c ? undefined : { color }} />
                <span className="truncate">{t(`tracking.channels.${c}`)}</span>
              </button>
            )
          })}
        </div>
      </div>
      <Input label={t('linkCentre.centre.name')} value={name} onChange={(e) => setName(e.target.value)} data-testid="quick-name" maxLength={120} />
      <Input label={wa ? t('linkCentre.centre.phone') : t('linkCentre.centre.url')} dir="ltr" inputMode={wa ? 'tel' : 'url'} value={target} onChange={(e) => setTarget(e.target.value)} data-testid="quick-target" placeholder={wa ? '+966…' : 'https://…'} />
      <div className="flex items-end gap-1.5">
        <Button type="submit" icon={<Link2 className="size-4" />} loading={make.isPending} disabled={!valid} data-testid="quick-make">{t('linkCentre.centre.make')}</Button>
        <Button type="button" variant="ghost" onClick={() => onMore({ name: name.trim(), channel })} data-testid="quick-more">{t('linkCentre.centre.more')}</Button>
      </div>
    </form>
  )
}
