import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { MessageCircle, Mail } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { apiPatch } from '@/lib/api'
import { BoardCard } from '@/components/ui'
import { OptionChips } from '@/components/boards/FilterChips'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'

type Key = 'whatsapp_silent_after_hours' | 'email_silent_after_hours'

/** Hours a channel may stay quiet before the sync board calls it silent. '' = measured from the channel's own rate. */
const HOURS = [12, 24, 48, 72, 168, 336]

/**
 * When WhatsApp and email replies from customers count as having gone quiet. One tap per channel, no list: the first chip
 * is "automatic" (the channel's own rate), the others fix the number. Admin settings only: the page already hides it from
 * everyone else, and the server refuses a non-admin on PATCH /settings.
 */
export function InboundSilenceCard({ whatsapp, email }: { whatsapp: number | null | undefined; email: number | null | undefined }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const apiError = useApiError()
  const [values, setValues] = useState<Record<Key, string>>({
    whatsapp_silent_after_hours: whatsapp == null ? '' : String(whatsapp),
    email_silent_after_hours: email == null ? '' : String(email),
  })

  const save = useMutation({
    mutationFn: (patch: Partial<Record<Key, number | null>>) => apiPatch('/settings', patch),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['settings'] })
      void queryClient.invalidateQueries({ queryKey: ['sync-health'] })
      toast(t('settings.saved'), 'success')
    },
    onError: (e) => toast(apiError(e), 'error'),
  })

  const options = [
    { key: '', label: t('settings.inboundSilence.auto') },
    ...HOURS.map((h) => ({ key: String(h), label: h % 24 === 0 ? t('settings.inboundSilence.days', { count: h / 24 }) : t('settings.inboundSilence.hours', { count: h }) })),
  ]

  const row = (key: Key, label: string, icon: typeof Mail) => {
    const Icon = icon

    return (
      <div className="space-y-1.5" data-testid={`inbound-silence-${key}`}>
        <div className="flex items-center gap-2 text-sm font-medium"><Icon aria-hidden className="size-4" />{label}</div>
        <OptionChips
          label={label}
          testId={`inbound-silence-chips-${key}`}
          options={options}
          value={values[key]}
          onChange={(next) => {
            setValues((prev) => ({ ...prev, [key]: next }))
            save.mutate({ [key]: next === '' ? null : Number(next) })
          }}
        />
      </div>
    )
  }

  return (
    <BoardCard icon={MessageCircle} tone="brand" title={t('settings.inboundSilence.title')} testId="inbound-silence-card">
      <div className="space-y-4">
        {row('whatsapp_silent_after_hours', t('settings.inboundSilence.whatsapp'), MessageCircle)}
        {row('email_silent_after_hours', t('settings.inboundSilence.email'), Mail)}
      </div>
    </BoardCard>
  )
}
