import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Plus } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { can, useAuth } from '@/stores/auth'
import { Button, Card, CardBody, ErrorState, Skeleton } from '@/components/ui'
import { ChoiceChips } from '@/components/messaging/ChoiceChips'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { fetchGallery, GALLERY_LAYOUTS, installFromGallery, sampleFill, type GalleryEntry, type GalleryLayout } from '@/features/messaging'

/**
 * Branded email layouts in Arabic and English. Each card is the email as the customer reads it, in its own colour;
 * one press copies it into the workspace as a draft that is switched off, to be read, edited and turned on.
 */
export function EmailGallery() {
  const { t } = useTranslation()
  const editable = can.editMessages(useAuth((s) => s.user))
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const [language, setLanguage] = useState<'all' | 'ar' | 'en'>('all')
  const [layout, setLayout] = useState<'all' | GalleryLayout>('all')

  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['message-templates', 'gallery'], queryFn: fetchGallery })
  const install = useMutation({
    mutationFn: (keys: string[]) => installFromGallery(keys),
    onSuccess: (result) => {
      toast(t('messaging.library.added', { n: result.installed.length }), 'success')
      void queryClient.invalidateQueries({ queryKey: ['message-templates'] })
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  if (isLoading) return <Skeleton className="h-64" />
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />

  const shown = data.entries.filter((e) => (language === 'all' || e.language === language) && (layout === 'all' || e.layout === layout))
  const missing = shown.filter((e) => e.installed_id === null).map((e) => e.key)

  return (
    <div className="space-y-3" data-testid="email-gallery">
      <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
        <ChoiceChips label={t('emailGallery.language')} value={language} onChange={setLanguage} testId="gallery-language" options={[{ key: 'all', label: t('studio.all') }, { key: 'ar', label: t('emailGallery.ar') }, { key: 'en', label: t('emailGallery.en') }]} />
        <ChoiceChips label={t('emailGallery.layout')} value={layout} onChange={setLayout} tone="soft" testId="gallery-layout" options={[{ key: 'all', label: t('studio.all') }, ...GALLERY_LAYOUTS.map((l) => ({ key: l, label: t(`emailGallery.layouts.${l}`) }))]} />
        <Button size="sm" variant="outline" className="ms-auto" icon={<Plus className="size-4" />} disabled={!editable || missing.length === 0} title={editable ? undefined : t('studio.readOnly')} loading={install.isPending} onClick={() => install.mutate(missing)} data-testid="gallery-add-all">
          {t('messaging.library.addShown', { n: missing.length })}
        </Button>
      </div>

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4" data-testid="gallery-grid">
        {shown.map((entry) => (
          <GalleryCard key={entry.key} entry={entry} busy={install.isPending || !editable} onAdd={() => install.mutate([entry.key])} />
        ))}
      </div>
    </div>
  )
}

function GalleryCard({ entry, busy, onAdd }: { entry: GalleryEntry; busy: boolean; onAdd: () => void }) {
  const { t } = useTranslation()
  const name = entry.name.replace(/^(معرض|Gallery):\s*/, '')
  const accent = entry.design.accent ?? 'var(--brand)'
  const dir = entry.language === 'ar' ? 'rtl' : 'ltr'

  return (
    <Card className="flex flex-col" data-testid={`gallery-${entry.key}`}>
      <CardBody className="flex h-full flex-col gap-3">
        <div className="flex items-center justify-between gap-2">
          <span className="truncate font-semibold" title={name}>{name}</span>
          <span className="shrink-0 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem] font-medium text-[var(--color-ink-muted)]">{t(`emailGallery.${entry.language}`)}</span>
        </div>
        <div className="flex-1 overflow-hidden rounded-[var(--radius-card)] border border-[var(--color-line)] bg-white text-[#1c1c1c]" dir={dir}>
          <div className="truncate border-b border-[#eee] bg-[#fafafa] px-3 py-1.5 text-[0.8125rem] font-semibold" title={entry.subject}>{sampleFill(entry.subject)}</div>
          <div className="h-1.5" style={{ background: accent }} data-testid={`gallery-accent-${entry.key}`} />
          <div className="space-y-2 px-3 py-3">
            {entry.design.heading && <p className="text-[0.9375rem] font-extrabold" style={{ color: accent }}>{sampleFill(entry.design.heading)}</p>}
            <p className="line-clamp-6 whitespace-pre-wrap break-words text-[0.8125rem] leading-relaxed">{sampleFill(entry.body)}</p>
          </div>
        </div>
        {entry.installed_id ? (
          <span className="inline-flex items-center justify-center gap-1.5 rounded-[var(--radius-control)] bg-[var(--brand-soft)] px-3 py-2 text-[0.875rem] font-semibold text-[var(--brand-text)]" data-testid="gallery-installed">
            <Check className="size-4" aria-hidden />{t('messaging.library.installed')}
          </span>
        ) : (
          <Button size="sm" variant="outline" icon={<Plus className="size-4" />} disabled={busy} onClick={onAdd} data-testid="gallery-add">{t('messaging.library.add')}</Button>
        )}
      </CardBody>
    </Card>
  )
}
