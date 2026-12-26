import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { MessageCircle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilledText } from '@/components/messaging/FilledText'
import { PhoneFrame } from '@/components/messaging/PhoneFrame'
import { TemplateLibrary } from '@/components/messaging/TemplateLibrary'
import { CompactList, CompactRow, DetailSheet, Skeleton } from '@/components/ui'
import { fetchMessageTemplates } from '@/features/conversations'
import { SAMPLE } from '@/features/messaging'
import type { MessageTemplate } from '@/types/api'

const TONE_ROW = { approved: 'good', pending: 'warn', rejected: 'bad', draft: 'neutral' } as const

/**
 * The workspace's WhatsApp templates as phones, each with the provider's approval state, and the ready-made ones
 * under them. Nothing here sends: adding a ready-made template puts it in switched off, to be read and turned on.
 */
export function WhatsappTemplateGallery() {
  const { t } = useTranslation()
  const mine = useQuery({ queryKey: ['message-templates', 'all'], queryFn: () => fetchMessageTemplates(true) })

  const [open, setOpen] = useState<string | null>(null)
  if (mine.isLoading) return <Skeleton className="h-40" />
  const list: MessageTemplate[] = mine.data?.templates ?? []

  const opened = list.find((x) => x.id === open) ?? null

  return (
    <section className="min-w-0 space-y-3" data-testid="wa-gallery">
      <h3 className="flex items-center gap-2 text-[0.9375rem] font-medium"><MessageCircle className="size-4 text-[var(--color-ink-muted)]" aria-hidden />{t('waCentre.gallery.title')}</h3>
      {list.length === 0 ? (
        <p className="text-sm text-[var(--color-ink-muted)]" data-testid="wa-gallery-empty">{t('waCentre.gallery.empty')} — {t('waCentre.gallery.add')}</p>
      ) : (
        <CompactList testId="wa-gallery-grid" label={t('waCentre.gallery.title')}>
          {list.map((tpl) => (
            <CompactRow
              key={tpl.id} testId="wa-gallery-card"
              tone={tpl.approval_status ? TONE_ROW[tpl.approval_status] : 'neutral'}
              mark={tpl.approval_status ? t(`waCentre.gallery.status.${tpl.approval_status}`) : undefined}
              title={tpl.name} subtitle={tpl.project_name} onOpen={() => setOpen(tpl.id)}
              figure={tpl.is_active ? undefined : t('waCentre.gallery.off')}
            >
              {tpl.approval_status && <span className="sr-only" data-testid="wa-gallery-status">{t(`waCentre.gallery.status.${tpl.approval_status}`)}</span>}
            </CompactRow>
          ))}
        </CompactList>
      )}
      <h3 className="pt-1 text-[0.9375rem] font-medium">{t('waCentre.gallery.readyTitle')}</h3>
      <TemplateLibrary only="whatsapp" />
      {opened && (
        <DetailSheet open onClose={() => setOpen(null)} title={opened.name} subtitle={opened.project_name} testId="wa-gallery-sheet">
          <PhoneFrame title={opened.project_name ?? t('messaging.you')} text={<FilledText text={opened.body} values={SAMPLE} />} />
        </DetailSheet>
      )}
    </section>
  )
}
