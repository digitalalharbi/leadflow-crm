import { useQuery } from '@tanstack/react-query'
import { MessageCircle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { FilledText } from '@/components/messaging/FilledText'
import { PhoneFrame } from '@/components/messaging/PhoneFrame'
import { TemplateLibrary } from '@/components/messaging/TemplateLibrary'
import { Badge, BoardGrid, Skeleton } from '@/components/ui'
import { fetchMessageTemplates } from '@/features/conversations'
import { SAMPLE } from '@/features/messaging'
import type { MessageTemplate } from '@/types/api'

const TONE = { approved: 'success', pending: 'warning', rejected: 'danger', draft: 'neutral' } as const

/**
 * The workspace's WhatsApp templates as phones, each with the provider's approval state, and the ready-made ones
 * under them. Nothing here sends: adding a ready-made template puts it in switched off, to be read and turned on.
 */
export function WhatsappTemplateGallery() {
  const { t } = useTranslation()
  const mine = useQuery({ queryKey: ['message-templates', 'all'], queryFn: () => fetchMessageTemplates(true) })

  if (mine.isLoading) return <Skeleton className="h-40" />
  const list: MessageTemplate[] = mine.data?.templates ?? []

  return (
    <section className="min-w-0 space-y-3" data-testid="wa-gallery">
      <h3 className="flex items-center gap-2 text-[0.9375rem] font-medium"><MessageCircle className="size-4 text-[var(--color-ink-muted)]" aria-hidden />{t('waCentre.gallery.title')}</h3>
      {list.length === 0 ? (
        <p className="text-sm text-[var(--color-ink-muted)]" data-testid="wa-gallery-empty">{t('waCentre.gallery.empty')} — {t('waCentre.gallery.add')}</p>
      ) : (
        <BoardGrid testId="wa-gallery-grid" min="15rem">
          {list.map((tpl) => (
            <div key={tpl.id} className="min-w-0 space-y-2 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-3" data-testid="wa-gallery-card">
              <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                <span className="min-w-0 flex-1 truncate text-[0.9375rem] font-medium" title={tpl.name}>{tpl.name}</span>
                {tpl.approval_status && <Badge tone={TONE[tpl.approval_status]} testId="wa-gallery-status">{t(`waCentre.gallery.status.${tpl.approval_status}`)}</Badge>}
                {!tpl.is_active && <Badge tone="neutral">{t('waCentre.gallery.off')}</Badge>}
              </div>
              <PhoneFrame title={tpl.project_name ?? t('messaging.you')} text={<FilledText text={tpl.body} values={SAMPLE} />} />
            </div>
          ))}
        </BoardGrid>
      )}
      <h3 className="pt-1 text-[0.9375rem] font-medium">{t('waCentre.gallery.readyTitle')}</h3>
      <TemplateLibrary only="whatsapp" />
    </section>
  )
}
