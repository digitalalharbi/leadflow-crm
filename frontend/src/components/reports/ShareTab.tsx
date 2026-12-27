import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Archive, ArrowDown, ArrowUp, BarChart3, CalendarClock, Camera, Copy, CopyPlus, Download, FileSpreadsheet, Pause, Pencil, Play, Mail, MessageCircle, Eye, EyeOff, GripVertical, KeyRound, Link2, Plus, RefreshCw, ShieldOff, Trash2 } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Badge, Button, Card, CardBody, CompactList, Drawer, EmptyState, ErrorState, Input, ChoiceSelect, Skeleton } from '@/components/ui'
import {
  createShare, deleteLayout, deleteShare, duplicateLayout, exportShare, fetchDraft, fetchLayouts, fetchShareAnalytics, fetchSharePreview, fetchShares, MONEY_SECTIONS, saveLayout, REPORT_TEMPLATES, regenerateShare, renameLayout, revokeShare, shareAction, updateShare,
  type LayoutItem, type ReportComponent, type ShareInput, type ReportLayoutTemplate, type ReportPreset, type ReportPresetKey, type ReportSection, type ReportShare, type ReportTemplate, type SectionVisibility, type ShareStatus,
} from '@/features/reportShares'
import { approveScheduleRecipients, createSchedule, deleteSchedule, fetchSchedules, updateSchedule, type ScheduleFrequency } from '@/features/reportSchedules'
import { AreaTrend } from '@/components/visual'
import { OptionChips } from '@/components/boards/FilterChips'
import { emailReport } from '@/features/emailDeliveries'
import { Modal, Textarea } from '@/components/ui'
import { ShareWhatsappProposal } from '@/components/reports/ShareWhatsappProposal'
import { ReportView } from '@/pages/SharedReport'
import { fetchPartners } from '@/features/partners'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'
import { formatLastSeen, formatDate } from '@/lib/format'
import { cn } from '@/lib/cn'
import { Hint } from '@/components/boards/Hint'
import { useBreakdown } from '@/features/breakdown'
import { platformColor } from '@/components/charts'

const ALL_PLATFORMS = ['meta', 'facebook', 'instagram', 'tiktok', 'snapchat', 'google_ads', 'linkedin', 'website', 'landing_page', 'manual']
/** An options object with nothing left in it is no options at all. */
const tidy = (o: LayoutItem['options']): LayoutItem['options'] => {
  const out = { ...(o?.metrics ? { metrics: o.metrics } : {}), ...(o?.platforms ? { platforms: o.platforms } : {}) }

  return Object.keys(out).length ? out : undefined
}

const STATUS_TONE: Record<ShareStatus, 'success' | 'warning' | 'danger' | 'neutral'> = { active: 'success', paused: 'warning', archived: 'neutral', expired: 'warning', revoked: 'danger' }

/**
 * Live reports behind a link: the links a workspace has handed out, who has opened them, and the
 * way to make another in three steps — which report, what it shows, who may open it.
 */
export function ShareTab({ startOpen = false }: { startOpen?: boolean }) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [editing, setEditing] = useState<ReportShare | 'new' | null>(startOpen ? 'new' : null)
  const [kindFilter, setKindFilter] = useState<'all' | 'live' | 'saved'>('all')
  const [analytics, setAnalytics] = useState<ReportShare | null>(null)
  const [preview, setPreview] = useState<ReportShare | null>(null)
  const [mailing, setMailing] = useState<ReportShare | null>(null)
  const [proposing, setProposing] = useState<ReportShare | null>(null)
  const [scheduling, setScheduling] = useState<ReportShare | null>(null)

  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['report-shares'], queryFn: fetchShares })

  const refresh = () => void queryClient.invalidateQueries({ queryKey: ['report-shares'] })

  const copy = async (url: string) => {
    try {
      await navigator.clipboard.writeText(url)
      toast(t('share.copied'), 'success')
    } catch {
      toast(url, 'info')
    }
  }

  const act = useMutation({
    mutationFn: async ({ kind, id }: { kind: 'revoke' | 'regenerate' | 'delete' | 'pause' | 'resume' | 'archive' | 'duplicate' | 'snapshot'; id: string }) => {
      if (kind === 'pause' || kind === 'resume' || kind === 'archive' || kind === 'duplicate' || kind === 'snapshot') await shareAction(id, kind)
      else if (kind === 'revoke') await revokeShare(id)
      else if (kind === 'regenerate') await regenerateShare(id)
      else await deleteShare(id)
    },
    onSuccess: (_, { kind }) => { toast(t(`share.done.${kind}`), 'success'); refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const download = useMutation({
    mutationFn: ({ id, name, format }: { id: string; name: string; format: 'csv' | 'xlsx' }) => exportShare(id, format, name.replace(/[^\p{L}\p{N}]+/gu, '-').replace(/^-+|-+$/g, '') || 'report'),
    onSuccess: () => toast(t('share.export.done'), 'success'),
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  // The bar is there from the first paint: the button is the one thing this tab is for, and it only waits (disabled, loading)
  // for the templates the builder needs. Hiding it until the list arrived made the tab jump and the button vanish on a retry.
  const bar = (
    <div className="flex flex-wrap items-center justify-between gap-2">
      <Hint text={t('share.intro')} />
      <Button icon={<Plus className="size-4" />} onClick={() => setEditing('new')} disabled={!data} loading={isLoading} data-testid="new-share">{t('share.new')}</Button>
    </div>
  )

  if (isError) return <div className="space-y-3" data-testid="share-tab">{bar}<Card><ErrorState onRetry={() => void refetch()} /></Card></div>
  if (isLoading || !data) return <div className="space-y-3" data-testid="share-tab">{bar}<Skeleton className="h-48" /></div>

  return (
    <div className="space-y-3" data-testid="share-tab">
      {bar}

      {data.shares.length === 0 ? (
        <ReportGallery
          presets={(data.presets ?? []).filter((p) => !p.needs_partner && !p.layout.some((row) => row.on && (data.unavailable ?? []).includes(row.key)))}
          onMade={(share) => { refresh(); void copy(share.url) }}
          onCustom={() => setEditing('new')}
        />
      ) : (
        <>
        {data.shares.some((x) => x.kind === 'snapshot') && data.shares.some((x) => x.kind !== 'snapshot') && (
          <OptionChips
            label={t('share.kindFilter.label')}
            value={kindFilter}
            onChange={(key) => setKindFilter(key as 'all' | 'live' | 'saved')}
            testId="share-kind-filter"
            options={[
              { key: 'all', label: `${t('share.kindFilter.all')} ${data.shares.length}` },
              { key: 'live', label: `${t('share.kindFilter.live')} ${data.shares.filter((x) => x.kind !== 'snapshot').length}` },
              { key: 'saved', label: `${t('share.kindFilter.saved')} ${data.shares.filter((x) => x.kind === 'snapshot').length}` },
            ]}
          />
        )}
        <CompactList testId="share-list">
          {data.shares.filter((x) => kindFilter === 'all' || (kindFilter === 'saved') === (x.kind === 'snapshot')).map((share) => (
            <li key={share.id} className="min-w-0 space-y-1.5 border-b border-[var(--color-border)] px-[var(--row-px)] py-2 last:border-b-0" data-testid={`share-${share.id}`} data-status={share.status}>
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                  <h3 className="t-section-title truncate" title={share.name}>{share.name}</h3>
                  <p className="t-caption">{t(`share.template.${share.template}`)}{share.partner ? ` · ${share.partner.name}` : ''} · {share.filters?.from ? `${share.filters.from} — ${share.filters.to}` : t('share.lastDays', { count: share.days })}{share.project ? ` · ${share.project.name}` : ''}</p>
                </div>
                <div className="flex flex-wrap items-center gap-1.5">
                  <Badge tone={STATUS_TONE[share.status]} testId="share-status">{t(`share.status.${share.status}`)}</Badge>
                  {share.kind === 'snapshot' && <Badge tone="info" testId="share-kind-snapshot">{t('share.frozen', { date: formatDate(share.snapshot?.generated_at ?? share.created_at, i18n.language) })}</Badge>}
                  {share.has_password && <Badge tone="neutral"><KeyRound className="size-3" aria-hidden />{t('share.protected')}</Badge>}
                </div>
              </div>

              <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                <span className="t-caption inline-flex items-center gap-1" data-testid="share-views"><Eye className="size-3.5" aria-hidden />{t('share.views', { count: share.view_count })}</span>
                <span className="t-caption" data-testid="share-last">{share.last_viewed_at ? t('share.lastViewed', { when: formatLastSeen(share.last_viewed_at, i18n.language) }) : t('share.neverViewed')}</span>
                {share.expires_at && <span className="t-caption">{t('share.expiresOn', { date: formatDate(share.expires_at, i18n.language) })}</span>}
              </div>

              {(share.schedules ?? []).length > 0 && (
                <p className="t-caption inline-flex flex-wrap items-center gap-x-2 gap-y-0.5" data-testid="share-schedules-line">
                  <CalendarClock className="size-3.5" aria-hidden />
                  {(share.schedules ?? []).map((s) => <span key={s.id} className={s.enabled ? undefined : 'line-through opacity-60'}>{t(`schedule.frequency.${s.frequency}`)}</span>)}
                </p>
              )}

              <div className="flex flex-wrap gap-1.5">
                <Button size="sm" icon={<Copy className="size-3.5" aria-hidden />} onClick={() => void copy(share.url)} disabled={share.status === 'revoked'} data-testid="share-copy">{t('share.copy')}</Button>
                <Button size="sm" variant="secondary" onClick={() => setEditing(share)} data-testid="share-edit">{t('share.edit')}</Button>
                <Button size="sm" variant="outline" icon={<Eye className="size-3.5" aria-hidden />} onClick={() => setPreview(share)} data-testid="share-preview">{t('share.preview')}</Button>
                {share.status === 'active' && <Button size="sm" variant="outline" icon={<MessageCircle className="size-3.5" aria-hidden />} onClick={() => window.open(`https://wa.me/?text=${encodeURIComponent(`${share.name}\n${share.url}`)}`, '_blank', 'noopener,noreferrer')} data-testid="share-whatsapp">{t('share.whatsapp')}</Button>}
                {share.status === 'active' && <Button size="icon" aria-label={t('share.waProposal.title', { name: share.name })} title={t('share.waProposal.title', { name: share.name })} variant="outline" icon={<MessageCircle className="size-4" aria-hidden />} onClick={() => setProposing(share)} data-testid="share-wa-propose" />}
                {share.status === 'active' && <Button size="sm" variant="outline" icon={<Mail className="size-3.5" aria-hidden />} onClick={() => setMailing(share)} data-testid="share-email">{t('emailDelivery.send')}</Button>}
                <Button size="icon" aria-label={t('share.export.csv')} title={t('share.export.csv')} variant="outline" icon={<Download className="size-4" aria-hidden />} onClick={() => download.mutate({ id: share.id, name: share.name, format: 'csv' })} data-testid="share-export-csv"/>
                <Button size="icon" aria-label={t('share.export.xlsx')} title={t('share.export.xlsx')} variant="outline" icon={<FileSpreadsheet className="size-4" aria-hidden />} onClick={() => download.mutate({ id: share.id, name: share.name, format: 'xlsx' })} data-testid="share-export-xlsx"/>
                <Button size="icon" aria-label={t('schedule.action')} title={t('schedule.action')} variant="outline" icon={<CalendarClock className="size-4" aria-hidden />} onClick={() => setScheduling(share)} data-testid="share-schedule"/>
                <Button size="icon" aria-label={t('share.analytics')} title={t('share.analytics')} variant="outline" icon={<BarChart3 className="size-4" aria-hidden />} onClick={() => setAnalytics(share)} data-testid="share-analytics"/>
                <Button size="icon" aria-label={t('share.regenerate')} title={t('share.regenerate')} variant="outline" icon={<RefreshCw className="size-4" aria-hidden />} loading={act.isPending} onClick={() => act.mutate({ kind: 'regenerate', id: share.id })} data-testid="share-regenerate"/>
                {share.status === 'active' && <Button size="icon" aria-label={t('share.pause')} title={t('share.pause')} icon={<Pause className="size-4" aria-hidden />} variant="outline" loading={act.isPending} onClick={() => act.mutate({ kind: 'pause', id: share.id })} data-testid="share-pause"/>}
                {(share.status === 'paused' || share.status === 'archived') && <Button size="icon" aria-label={t('share.resume')} title={t('share.resume')} icon={<Play className="size-4" aria-hidden />} variant="outline" loading={act.isPending} onClick={() => act.mutate({ kind: 'resume', id: share.id })} data-testid="share-resume"/>}
                <Button size="icon" aria-label={t('share.duplicate')} title={t('share.duplicate')} icon={<CopyPlus className="size-4" aria-hidden />} variant="outline" loading={act.isPending} onClick={() => act.mutate({ kind: 'duplicate', id: share.id })} data-testid="share-duplicate"/>
                {share.kind !== 'snapshot' && <Button size="icon" aria-label={t('share.snapshot')} title={t('share.snapshot')} icon={<Camera className="size-4" aria-hidden />} variant="outline" loading={act.isPending} onClick={() => act.mutate({ kind: 'snapshot', id: share.id })} data-testid="share-snapshot"/>}
                {share.status !== 'archived' && share.status !== 'revoked' && <Button size="icon" aria-label={t('share.archive')} title={t('share.archive')} icon={<Archive className="size-4" aria-hidden />} variant="ghost" loading={act.isPending} onClick={() => act.mutate({ kind: 'archive', id: share.id })} data-testid="share-archive"/>}
                {share.status !== 'revoked' && (
                  <Button size="icon" aria-label={t('share.revoke')} title={t('share.revoke')} variant="outline" icon={<ShieldOff className="size-4" aria-hidden />} loading={act.isPending} onClick={() => act.mutate({ kind: 'revoke', id: share.id })} data-testid="share-revoke"/>
                )}
                <Button size="icon" aria-label={t('common.delete')} title={t('common.delete')} variant="ghost" icon={<Trash2 className="size-4" aria-hidden />} loading={act.isPending} onClick={() => act.mutate({ kind: 'delete', id: share.id })} data-testid="share-delete"/>
              </div>
            </li>
          ))}
        </CompactList>
        </>
      )}

      <ShareAnalyticsDrawer share={analytics} onClose={() => setAnalytics(null)} />
      <SharePreviewDrawer share={preview} onClose={() => setPreview(null)} />
      <ShareEmailDialog share={mailing} onClose={() => setMailing(null)} />
      <ShareWhatsappProposal share={proposing} onClose={() => setProposing(null)} />
      <ScheduleDialog share={scheduling} onClose={() => setScheduling(null)} onChanged={refresh} />

      <ShareBuilder
        key={typeof editing === 'object' && editing ? editing.id : 'new'}
        open={editing !== null}
        share={editing === 'new' ? null : editing}
        templates={data.templates}
        presets={data.presets ?? []}
        unavailable={data.unavailable ?? []}
        components={data.components ?? []}
        onClose={() => setEditing(null)}
        onSaved={(share) => { setEditing(null); refresh(); void copy(share.url) }}
      />
    </div>
  )
}

/**
 * First run: ready-made reports, one tap each. A live link opens the numbers as they are now; a saved
 * copy freezes them as of today. The preview shows the report as the server would build it, kept nowhere.
 */
export function ReportGallery({ presets, onMade, onCustom }: { presets: ReportPreset[]; onMade: (share: ReportShare) => void; onCustom: () => void }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [previewing, setPreviewing] = useState<ReportPreset | null>(null)

  const make = useMutation({
    mutationFn: async ({ preset, saved }: { preset: ReportPreset; saved: boolean }) => {
      const created = await createShare({ name: t(`share.preset.${preset.key}`), preset: preset.key })

      return saved ? shareAction(created.share.id, 'snapshot') : created
    },
    onSuccess: (result) => { toast(t('share.gallery.made'), 'success'); onMade(result.share) },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (presets.length === 0) {
    return <Card><CardBody><EmptyState icon={<Link2 className="size-6" />} title={t('share.emptyTitle')} body={t('share.emptyBody')} /></CardBody></Card>
  }

  return (
    <section className="space-y-3" data-testid="report-gallery">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="t-section-title">{t('share.gallery.title')}</h3>
        <Button size="sm" variant="outline" icon={<Plus className="size-3.5" aria-hidden />} onClick={onCustom} data-testid="gallery-custom">{t('share.gallery.custom')}</Button>
      </div>
      <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        {presets.map((p) => (
          <li key={p.key} className="flex min-w-0 flex-col justify-between gap-3 rounded-[var(--radius-card)] bg-[var(--color-surface)] p-3 shadow-[var(--shadow-card)]" data-testid={`gallery-${p.key}`}>
            <div className="min-w-0">
              <h4 className="t-small truncate font-semibold" title={t(`share.preset.${p.key}`)}>{t(`share.preset.${p.key}`)}</h4>
              <p className="t-caption">{t(`share.presetHint.${p.key}`)}</p>
            </div>
            <div className="flex flex-wrap gap-1.5">
              <Button size="sm" icon={<Link2 className="size-3.5" aria-hidden />} loading={make.isPending} onClick={() => make.mutate({ preset: p, saved: false })} data-testid={`gallery-live-${p.key}`}>{t('share.gallery.live')}</Button>
              <Button size="sm" variant="secondary" icon={<Camera className="size-3.5" aria-hidden />} loading={make.isPending} onClick={() => make.mutate({ preset: p, saved: true })} data-testid={`gallery-saved-${p.key}`}>{t('share.gallery.saved')}</Button>
              <Button size="sm" variant="outline" icon={<Eye className="size-3.5" aria-hidden />} onClick={() => setPreviewing(p)} data-testid={`gallery-preview-${p.key}`}>{t('share.preview')}</Button>
            </div>
          </li>
        ))}
      </ul>
      <DraftPreviewDrawer open={previewing !== null} body={previewing ? { name: t(`share.preset.${previewing.key}`), preset: previewing.key } : null} onClose={() => setPreviewing(null)} />
    </section>
  )
}

/**
 * The builder: which report (a template), what it shows (each section a switch, money marked),
 * and who may open it (a password, an end date). Saving copies the link.
 */
function ShareBuilder({ open, share, templates, presets, unavailable, components, onClose, onSaved }: {
  open: boolean
  share: ReportShare | null
  templates: { key: ReportTemplate; sections: Record<ReportSection, boolean>; layout: LayoutItem[] }[]
  presets: ReportPreset[]
  unavailable: ReportSection[]
  components: ReportComponent[]
  onClose: () => void
  onSaved: (share: ReportShare) => void
}) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const [name, setName] = useState(share?.name ?? '')
  const [template, setTemplate] = useState<ReportTemplate>(share?.template ?? 'executive')
  const [layout, setLayout] = useState<LayoutItem[]>(share?.layout ?? templates.find((x) => x.key === 'executive')!.layout)
  const [compare, setCompare] = useState(share?.compare ?? false)
  const [refreshSeconds, setRefreshSeconds] = useState(String(share?.refresh_seconds ?? 60))
  const [defaultView, setDefaultView] = useState<'page' | 'slides'>(share?.default_view ?? 'page')
  const [allowDownload, setAllowDownload] = useState(share?.allow_download ?? false)
  const [dragging, setDragging] = useState<number | null>(null)
  const [days, setDays] = useState(share?.filters?.from ? 'custom' : String(share?.days ?? 30))
  const [from, setFrom] = useState(share?.filters?.from ?? '')
  const [to, setTo] = useState(share?.filters?.to ?? '')
  const [platforms, setPlatforms] = useState<string[]>(share?.filters?.platforms ?? [])
  const [dimension, setDimension] = useState(share?.filters?.dimension ?? 'platform')
  const breakdownOn = layout.some((row) => row.key === 'breakdown' && row.on)
  // A person or an ad is named only on the workspace's own screen; a link a client opens carries counts alone.
  const dimensions = useBreakdown('platform', {}).data?.dimensions.filter((d) => d.kind === 'column' || d.kind === 'field')
  const [password, setPassword] = useState('')
  const [removePassword, setRemovePassword] = useState(false)
  const [expires, setExpires] = useState(share?.expires_at?.slice(0, 10) ?? '')
  const [partnerId, setPartnerId] = useState(share?.partner?.id ?? '')
  const { data: partners } = useQuery({ queryKey: ['partners-simple'], queryFn: () => fetchPartners(30), enabled: open, select: (d) => d.partners })

  const [preset, setPreset] = useState<ReportPresetKey | null>(null)

  const pick = (key: ReportTemplate) => {
    setPreset(null)
    setTemplate(key)
    setLayout(templates.find((x) => x.key === key)!.layout)
  }

  /** A preset fills the form in; everything on it can still be changed. */
  const applyPreset = (p: ReportPreset) => {
    setPreset(p.key)
    setTemplate(p.template)
    setLayout(p.layout)
    setCompare(p.compare)
    setDays(String(p.days))
    setRefreshSeconds(String(p.refresh_seconds))
    if (!name.trim()) setName(t(`share.preset.${p.key}`))
  }
  /** A preset whose pages are built from what this person may not see is not offered to them. */
  const offered = (p: ReportPreset) => !p.layout.some((row) => row.on && unavailable.includes(row.key))

  const move = (from: number, to: number) => setLayout((prev) => {
    if (to < 0 || to >= prev.length || from === to) return prev
    const next = [...prev]
    const [item] = next.splice(from, 1)
    next.splice(to, 0, item)

    return next
  })
  const change = (key: ReportSection, patch: Partial<LayoutItem>) => setLayout((prev) => prev.map((row) => (row.key === key ? { ...row, ...patch } : row)))

  const payload = () => ({
        name,
        ...(!share && preset ? { preset } : {}),
        template,
        layout,
        sections: Object.fromEntries(layout.map((row) => [row.key, row.on])),
        compare,
        refresh_seconds: Number(refreshSeconds) || 60,
        default_view: defaultView,
        allow_download: allowDownload,
        days: Number(days) || 30,
        filters: (days === 'custom' && from && to) || platforms.length || (breakdownOn && dimension !== 'platform')
          ? { ...(days === 'custom' && from && to ? { from, to } : {}), ...(platforms.length ? { platforms } : {}), ...(breakdownOn && dimension !== 'platform' ? { dimension } : {}) }
          : null,
        expires_at: expires ? new Date(`${expires}T23:59:59`).toISOString() : null,
        partner_id: template === 'partner' ? partnerId || null : null,
        ...(password ? { password } : removePassword ? { password: null } : {}),
  })

  const [drafting, setDrafting] = useState(false)
  const layouts = useQuery({ queryKey: ['report-layouts'], queryFn: fetchLayouts, enabled: open, select: (d) => d.layouts })
  const queryClient = useQueryClient()
  const keepLayout = useMutation({
    mutationFn: () => saveLayout({ name, layout, compare, days: Number(days) || 30 }),
    onSuccess: () => { toast(t('common.saved'), 'success'); void queryClient.invalidateQueries({ queryKey: ['report-layouts'] }) },
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const dropLayout = useMutation({
    mutationFn: (id: string) => deleteLayout(id),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ['report-layouts'] }),
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const applyLayout = (l: ReportLayoutTemplate) => { setPreset(null); setLayout(l.layout); setCompare(l.compare); setDays(String(l.days)) }
  const registry = new Map(components.map((c) => [c.key, c]))
  /** The figures a component carries now: what was chosen, or every one it can. */
  const chosen = (row: LayoutItem, c: ReportComponent) => row.options?.metrics ?? c.metrics
  const toggleMetric = (row: LayoutItem, c: ReportComponent, metric: string) => {
    const now = chosen(row, c)
    const next = now.includes(metric) ? now.filter((m) => m !== metric) : c.metrics.filter((m) => now.includes(m) || m === metric)
    // A component with nothing left would be an empty box: the last figure stays.
    if (next.length === 0) return
    change(row.key, { options: tidy({ ...row.options, metrics: next.length === c.metrics.length ? undefined : next }) })
  }
  /** The sources a component may be narrowed to: the report's own pick, or every platform. */
  const sourceKeys = platforms.length ? platforms : ALL_PLATFORMS
  const toggleSource = (row: LayoutItem, key: string) => {
    const now = row.options?.platforms ?? sourceKeys
    const next = now.includes(key) ? now.filter((p) => p !== key) : sourceKeys.filter((p) => now.includes(p) || p === key)
    if (next.length === 0) return
    change(row.key, { options: tidy({ ...row.options, platforms: next.length === sourceKeys.length ? undefined : next }) })
  }

  const save = useMutation({
    mutationFn: () => {
      const body = payload()

      return share ? updateShare(share.id, body) : createShare(body)
    },
    onSuccess: (result) => { toast(t('common.saved'), 'success'); onSaved(result.share) },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const money = layout.filter((row) => row.on && MONEY_SECTIONS.includes(row.key))

  return (
    <Drawer
      open={open}
      onClose={onClose}
      title={share ? t('share.edit') : t('share.new')}
      size="lg"
      testId="share-builder"
      footer={(
        <div className="flex flex-wrap items-center gap-2">
          <Button disabled={!name.trim()} loading={save.isPending} onClick={() => save.mutate()} data-testid="share-save">{t('common.save')}</Button>
          <Button variant="outline" icon={<Eye className="size-4" />} onClick={() => setDrafting(true)} data-testid="share-draft-preview">{t('share.draftPreview')}</Button>
        </div>
      )}
    >
      <div className="space-y-5">
        <Input label={t('share.name')} value={name} data-testid="share-name" onChange={(e) => setName(e.target.value)} />

        {/* Ready-made reports: who it is for, how far back it looks, what it carries. */}
        {!share && presets.length > 0 && (
          <fieldset className="space-y-2">
            <legend className="t-small mb-1 font-medium">{t('share.step.preset')}</legend>
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-3" data-testid="share-presets">
              {presets.map((p) => (
                <button
                  key={p.key}
                  type="button"
                  aria-pressed={preset === p.key}
                  disabled={!offered(p)}
                  data-testid={`share-preset-${p.key}`}
                  onClick={() => applyPreset(p)}
                  className={cn('pressable rounded-xl border p-2 text-start disabled:opacity-50', preset === p.key ? 'border-[var(--brand)] bg-[var(--brand-soft)]' : 'border-[var(--color-border)]')}
                >
                  <span className="t-small block font-semibold">{t(`share.preset.${p.key}`)}</span>
                  <span className="t-caption block">{offered(p) ? t(`share.presetHint.${p.key}`) : t('share.presetUnavailable')}</span>
                </button>
              ))}
            </div>
          </fieldset>
        )}

        <fieldset className="space-y-2">
          <legend className="t-small mb-1 font-medium">{t('share.step.template')}</legend>
          <div className="grid grid-cols-2 gap-2 sm:grid-cols-3" data-testid="share-templates">
            {REPORT_TEMPLATES.map((key) => (
              <button
                key={key}
                type="button"
                aria-pressed={template === key}
                data-testid={`share-template-${key}`}
                onClick={() => pick(key)}
                className={cn('pressable rounded-xl border p-2 text-start', template === key ? 'border-[var(--brand)] bg-[var(--brand-soft)]' : 'border-[var(--color-border)]')}
              >
                <span className="t-small block font-semibold">{t(`share.template.${key}`)}</span>
                <span className="t-caption block">{t(`share.templateHint.${key}`)}</span>
              </button>
            ))}
          </div>
        </fieldset>

        {/* A partner's report: their own leads, and never the company's cost or anyone else's data. */}
        {template === 'partner' && (
          <div className="space-y-1" data-testid="share-partner-box">
            <OptionChips label={t('share.partner')} value={partnerId} testId="share-partner" onChange={setPartnerId}
              options={(partners ?? []).map((p) => ({ key: p.id, label: p.name }))} />
            <Hint text={t('share.partnerHint')} />
          </div>
        )}

        {/* Layouts kept for next time: one tap starts a report from one. */}
        <div className="flex flex-wrap items-center gap-1.5" data-testid="share-layouts">
          <span className="t-caption">{t('share.layouts.title')}</span>
          {(layouts.data ?? []).map((l) => (
            <LayoutChip key={l.id} layout={l} onApply={() => applyLayout(l)} onDelete={() => dropLayout.mutate(l.id)} />
          ))}
          <Button size="sm" variant="outline" disabled={!name.trim()} loading={keepLayout.isPending} onClick={() => keepLayout.mutate()} data-testid="share-layout-save">{t('share.layouts.save')}</Button>
        </div>

        <fieldset className="space-y-2">
          <legend className="t-small mb-1 flex items-center gap-1 font-medium">{t('share.step.sections')}<Hint text={t('share.layoutHint')} /></legend>
          <ol className="space-y-1" data-testid="share-sections">
            {layout.map((row, index) => row.key === 'statement' && template !== 'partner' ? null : (
              <li
                key={row.key}
                draggable
                data-testid={`share-row-${row.key}`}
                onDragStart={() => setDragging(index)}
                onDragOver={(e) => e.preventDefault()}
                onDrop={() => { if (dragging !== null) move(dragging, index); setDragging(null) }}
                onDragEnd={() => setDragging(null)}
                className={cn('flex flex-wrap items-center gap-2 rounded-lg border px-2 py-1.5', row.on ? 'border-[var(--color-line)] bg-[var(--color-surface)]' : 'border-transparent bg-[var(--color-surface-muted)] opacity-70', dragging === index && 'opacity-50')}
              >
                <GripVertical className="size-4 shrink-0 cursor-grab text-[var(--color-ink-subtle)]" aria-hidden />
                <span className="t-small flex min-w-0 flex-1 items-center gap-1.5">
                  {t(`share.section.${row.key}`)}
                  {MONEY_SECTIONS.includes(row.key) && <Badge tone="warning">{t('share.money')}</Badge>}
                </span>
                <span className="flex items-center gap-0.5">
                  <Button size="icon" variant="ghost" aria-label={t('share.moveUp')} disabled={index === 0} data-testid={`share-up-${row.key}`} icon={<ArrowUp className="size-4" />} onClick={() => move(index, index - 1)} />
                  <Button size="icon" variant="ghost" aria-label={t('share.moveDown')} disabled={index === layout.length - 1} data-testid={`share-down-${row.key}`} icon={<ArrowDown className="size-4" />} onClick={() => move(index, index + 1)} />
                </span>
                <OptionChips
                  label={t('share.visibility')}
                  value={row.visible_to}
                  testId={`share-visibility-${row.key}`}
                  onChange={(v) => change(row.key, { visible_to: v as SectionVisibility })}
                  options={[{ key: 'public', label: t('share.visibleTo.public') }, { key: 'team', label: t('share.visibleTo.team') }]}
                />
                <OptionChips
                  label={t('share.scope')}
                  value={row.days === null ? '' : String(row.days)}
                  testId={`share-scope-${row.key}`}
                  onChange={(v) => change(row.key, { days: v === '' ? null : Number(v) })}
                  options={[{ key: '', label: t('share.scopeReport') }, ...[7, 30, 90, 365].map((d) => ({ key: String(d), label: t('share.lastDays', { count: d }) }))]}
                />
                <label className="flex cursor-pointer items-center gap-1.5">
                  {row.on ? <Eye className="size-4 text-[var(--brand)]" aria-hidden /> : <EyeOff className="size-4 text-[var(--color-ink-subtle)]" aria-hidden />}
                  <input
                    type="checkbox"
                    role="switch"
                    checked={row.on}
                    aria-label={t(`share.section.${row.key}`)}
                    data-testid={`share-section-${row.key}`}
                    onChange={(e) => change(row.key, { on: e.target.checked })}
                    className="size-4 accent-[var(--brand)]"
                  />
                </label>
                {row.on && registry.get(row.key)?.by_platform && (
                  <div className="flex w-full flex-wrap items-center gap-1 ps-6" role="group" aria-label={t('share.platforms')} data-testid={`share-sources-${row.key}`}>
                    {sourceKeys.map((key) => {
                      const on = (row.options?.platforms ?? sourceKeys).includes(key)

                      return (
                        <button key={key} type="button" aria-pressed={on} title={t(`platforms.${key}`, { defaultValue: key })} data-testid={`share-source-${row.key}-${key}`} onClick={() => toggleSource(row, key)}
                          className={cn('pressable inline-flex max-w-32 items-center gap-1 rounded-full px-2 py-0.5 text-[0.8125rem] font-medium', on ? 'bg-[var(--brand-soft)] text-[var(--brand-text)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-subtle)] line-through')}>
                          <span aria-hidden className="size-2 shrink-0 rounded-full" style={{ background: platformColor(key) }} />
                          <span className="truncate">{t(`platforms.${key}`, { defaultValue: key })}</span>
                        </button>
                      )
                    })}
                  </div>
                )}
                {row.on && registry.get(row.key) && registry.get(row.key)!.metrics.length > 0 && (
                  <div className="flex w-full flex-wrap items-center gap-1 ps-6" role="group" aria-label={t('share.figures')} data-testid={`share-metrics-${row.key}`}>
                    {registry.get(row.key)!.metrics.map((m) => {
                      const c = registry.get(row.key)!
                      const on = chosen(row, c).includes(m)

                      return (
                        <button key={m} type="button" aria-pressed={on} data-testid={`share-metric-${row.key}-${m}`} onClick={() => toggleMetric(row, c, m)}
                          className={cn('pressable rounded-full px-2 py-0.5 text-[0.8125rem] font-medium', on ? 'bg-[var(--brand-soft)] text-[var(--brand-text)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-subtle)] line-through')}>
                          {t(`share.metric.${m}`)}
                        </button>
                      )
                    })}
                  </div>
                )}
              </li>
            ))}
          </ol>
          {money.length > 0 && <p className="t-caption text-[var(--color-warning)]" data-testid="share-money-warning">{t('share.moneyWarning')}</p>}
        </fieldset>

        <fieldset className="grid gap-3 sm:grid-cols-2">
          <label className="flex cursor-pointer items-center justify-between gap-3 rounded-lg px-2 py-1.5 hover:bg-[var(--color-surface-muted)]">
            <span className="t-small">{t('share.compare')}<span className="t-caption block">{t('share.compareHint')}</span></span>
            <input type="checkbox" role="switch" checked={compare} data-testid="share-compare" onChange={(e) => setCompare(e.target.checked)} className="size-4 accent-[var(--brand)]" />
          </label>
          <OptionChips label={t('share.refresh')} value={refreshSeconds} testId="share-refresh" onChange={setRefreshSeconds}
            options={[30, 60, 300, 900].map((v) => ({ key: String(v), label: t(`share.refreshEvery.${v}`) }))} />
          <OptionChips label={t('share.public.view')} value={defaultView} testId="share-default-view" onChange={(k) => setDefaultView(k === 'slides' ? 'slides' : 'page')}
            options={[{ key: 'page', label: t('share.public.page') }, { key: 'slides', label: t('share.public.slides') }]} />
          <label className="flex cursor-pointer items-center justify-between gap-3 rounded-lg px-2 py-1.5 hover:bg-[var(--color-surface-muted)]">
            <span className="t-small">{t('share.allowDownload')}</span>
            <input type="checkbox" role="switch" checked={allowDownload} data-testid="share-allow-download" onChange={(e) => setAllowDownload(e.target.checked)} className="size-4 accent-[var(--brand)]" />
          </label>
        </fieldset>

        <div className="grid gap-3 sm:grid-cols-2">
          <OptionChips label={t('share.period')} value={days} testId="share-days" onChange={setDays}
            options={[...[7, 30, 90, 365].map((d) => ({ key: String(d), label: t('share.lastDays', { count: d }) })), { key: 'custom', label: t('share.customDates') }]} />
          <Input type="date" label={t('share.expires')} hint={t('common.optional')} value={expires} data-testid="share-expires" onChange={(e) => setExpires(e.target.value)} />
        </div>

        {days === 'custom' && (
          <div className="grid gap-3 sm:grid-cols-2">
            <Input type="date" label={t('share.from')} value={from} max={to || undefined} data-testid="share-from" onChange={(e) => setFrom(e.target.value)} />
            <Input type="date" label={t('share.to')} value={to} min={from || undefined} data-testid="share-to" onChange={(e) => setTo(e.target.value)} />
          </div>
        )}

        <fieldset className="space-y-2" data-testid="share-platforms">
          <legend className="t-small font-medium">{t('share.platforms')}</legend>
          <div className="flex flex-wrap gap-1.5">
            {ALL_PLATFORMS.map((key) => (
              <button key={key} type="button" aria-pressed={platforms.includes(key)} onClick={() => setPlatforms((now) => (now.includes(key) ? now.filter((p) => p !== key) : [...now, key]))}
                className={cn('rounded-full border px-3 py-1 text-sm', platforms.includes(key) ? 'border-transparent bg-[var(--brand)] text-[var(--brand-contrast)]' : 'border-[var(--color-line)]')}>
                {t(`platforms.${key}`, { defaultValue: key })}
              </button>
            ))}
          </div>
          <Hint text={t('share.platformsHint')} />
        </fieldset>

        {breakdownOn && (dimensions?.length ?? 0) > 1 && (
          <OptionChips label={t('share.breakdownBy')} testId="share-breakdown-dimension" value={dimension} onChange={setDimension}
            options={dimensions!.map((d) => ({ key: d.key, label: d.label ?? t(`breakdown.dimension.${d.key}`) }))} />
        )}

        <div className="space-y-1">
          <Input
            type="text"
            label={t('share.password')}
            hint={share?.has_password ? t('share.passwordKeep') : t('common.optional')}
            value={password}
            autoComplete="off"
            data-testid="share-password"
            onChange={(e) => { setPassword(e.target.value); setRemovePassword(false) }}
          />
          {share?.has_password && (
            <label className="t-caption flex items-center gap-2">
              <input type="checkbox" checked={removePassword} data-testid="share-remove-password" onChange={(e) => { setRemovePassword(e.target.checked); if (e.target.checked) setPassword('') }} className="size-4 accent-[var(--brand)]" />
              {t('share.removePassword')}
            </label>
          )}
        </div>
      </div>

      <DraftPreviewDrawer open={drafting} body={drafting ? { ...payload(), password: undefined } as ShareInput : null} onClose={() => setDrafting(false)} />
    </Drawer>
  )
}

/** The report as the form stands, before anything is saved or shared: built by the server, kept nowhere. */
export function DraftPreviewDrawer({ open, body, onClose }: { open: boolean; body: ShareInput | null; onClose: () => void }) {
  const { t } = useTranslation()
  const { data, isLoading, isError } = useQuery({
    queryKey: ['share-draft', JSON.stringify(body)],
    queryFn: () => fetchDraft(body as ShareInput),
    enabled: open && body !== null,
    retry: false,
    staleTime: 0,
  })

  return (
    <Drawer open={open} onClose={onClose} title={t('share.draftPreview')} description={t('share.previewHint')} size="xl" testId="share-draft-drawer">
      {isError ? <p className="t-caption" data-testid="share-draft-error">{t('share.draftError')}</p> : isLoading || !data ? <Skeleton className="h-64" /> : <ReportView data={{ ...data, workspace: data.workspace ?? { name: null, color: null, logo_url: null } }} />}
    </Drawer>
  )
}


/** Who opened a link, and when: the views over time, how many different people, and the last few. */
function ShareAnalyticsDrawer({ share, onClose }: { share: ReportShare | null; onClose: () => void }) {
  const { t, i18n } = useTranslation()
  const { data, isLoading } = useQuery({ queryKey: ['share-analytics', share?.id], queryFn: () => fetchShareAnalytics(share!.id), enabled: share !== null })
  const day = new Intl.DateTimeFormat(i18n.language.startsWith('ar') ? 'ar-SA-u-nu-latn' : 'en-US', { day: 'numeric', month: 'short' })

  return (
    <Drawer open={share !== null} onClose={onClose} title={t('share.analyticsTitle', { name: share?.name ?? '' })} size="md" testId="share-analytics-drawer">
      {isLoading || !data ? <Skeleton className="h-48" /> : (
        <div className="space-y-4">
          <div className="grid grid-cols-3 gap-2 text-center">
            {([['total', data.total], ['unique', data.unique]] as const).map(([key, value]) => (
              <div key={key} className="rounded-xl bg-[var(--color-surface-muted)] p-2"><p className="t-metric" dir="ltr" data-testid={`analytics-${key}`}>{value}</p><p className="t-caption">{t(`share.analyticsStat.${key}`)}</p></div>
            ))}
            <div className="rounded-xl bg-[var(--color-surface-muted)] p-2"><p className="t-small font-semibold" data-testid="analytics-last">{data.last_viewed_at ? formatLastSeen(data.last_viewed_at, i18n.language) : '—'}</p><p className="t-caption">{t('share.analyticsStat.last')}</p></div>
          </div>
          <AreaTrend height={120} axes valueLabel={t('share.analyticsStat.total')} points={data.daily.map((p) => ({ label: day.format(new Date(p.date)), value: p.views }))} />
          <ul className="space-y-1" data-testid="analytics-recent">
            {data.recent.map((r, i) => (
              <li key={i} className="flex items-center justify-between rounded-lg bg-[var(--color-surface-muted)] px-3 py-1.5 text-[0.875rem]">
                <span>{formatLastSeen(r.at, i18n.language)}</span><span className="t-caption">{t(`share.device.${r.device}`, { defaultValue: r.device })}</span>
              </li>
            ))}
          </ul>
        </div>
      )}
    </Drawer>
  )
}


/** The report as the team sees it — every section that is on, the team-only ones too. */
function SharePreviewDrawer({ share, onClose }: { share: ReportShare | null; onClose: () => void }) {
  const { t } = useTranslation()
  const { data, isLoading } = useQuery({ queryKey: ['share-preview', share?.id], queryFn: () => fetchSharePreview(share!.id), enabled: share !== null })

  return (
    <Drawer open={share !== null} onClose={onClose} title={t('share.previewTitle', { name: share?.name ?? '' })} description={t('share.previewHint')} size="xl" testId="share-preview-drawer">
      {isLoading || !data ? <Skeleton className="h-64" /> : <ReportView data={{ ...data, workspace: data.workspace ?? { name: null, color: null, logo_url: null } }} />}
    </Drawer>
  )
}


/** Email the link to a report to a few people. The email carries the link — never the numbers or the password. */
function ShareEmailDialog({ share, onClose }: { share: ReportShare | null; onClose: () => void }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const [recipients, setRecipients] = useState('')
  const [message, setMessage] = useState('')
  const list = recipients.split(/[\s,;،]+/).map((r) => r.trim()).filter(Boolean)

  const send = useMutation({
    mutationFn: () => emailReport(share!.id, { recipients: list, message: message || undefined }),
    onSuccess: (result) => {
      void queryClient.invalidateQueries({ queryKey: ['email-deliveries'] })
      const loggedOnly = result.deliveries.every((d) => d.provider === 'log')
      toast(loggedOnly ? t('emailDelivery.notDelivered') : t('emailDelivery.queued', { count: result.deliveries.length }), loggedOnly ? 'info' : 'success')
      setRecipients('')
      setMessage('')
      onClose()
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  return (
    <Modal
      open={share !== null}
      onClose={onClose}
      title={share ? t('emailDelivery.sendTitle', { name: share.name }) : ''}
      size="sm"
      footer={<Button disabled={list.length === 0 || list.length > 20} loading={send.isPending} onClick={() => send.mutate()} data-testid="share-email-send">{t('emailDelivery.sendNow')}</Button>}
    >
      <div className="space-y-3" data-testid="share-email-dialog">
        <Textarea label={t('emailDelivery.recipients')} hint={t('emailDelivery.recipientsHint')} dir="ltr" rows={3} value={recipients} onChange={(e) => setRecipients(e.target.value)} data-testid="share-email-recipients" />
        <Textarea label={t('emailDelivery.message')} rows={2} value={message} onChange={(e) => setMessage(e.target.value)} />
      </div>
    </Modal>
  )
}


const WEEKDAYS = [7, 1, 2, 3, 4, 5, 6] as const

/**
 * A report that sends itself: every day, every week on a weekday, every month on a day — at an hour
 * of the workspace's own clock, to a list of people, as a link. The existing schedules are listed
 * (each can be paused or removed), and a new one is a few fields.
 */
function ScheduleDialog({ share, onClose, onChanged }: { share: ReportShare | null; onClose: () => void; onChanged: () => void }) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [frequency, setFrequency] = useState<ScheduleFrequency>('weekly')
  const [weekday, setWeekday] = useState('7')
  const [monthDay, setMonthDay] = useState('1')
  const [hour, setHour] = useState('8')
  const [recipients, setRecipients] = useState('')
  const [message, setMessage] = useState('')
  const [attach, setAttach] = useState<'' | 'xlsx' | 'csv'>('')

  const key = ['report-schedules', share?.id]
  const { data } = useQuery({ queryKey: key, queryFn: () => fetchSchedules(share!.id), enabled: share !== null })
  const done = () => { void queryClient.invalidateQueries({ queryKey: key }); onChanged() }
  const list = recipients.split(/[\s,;،]+/).map((r) => r.trim()).filter(Boolean)

  const add = useMutation({
    mutationFn: () => createSchedule(share!.id, {
      frequency, send_hour: Number(hour), recipients: list, message: message || null, attach: attach || null,
      ...(frequency === 'weekly' ? { weekday: Number(weekday) } : {}), ...(frequency === 'monthly' ? { month_day: Number(monthDay) } : {}),
    }),
    onSuccess: () => { setRecipients(''); setMessage(''); toast(t('schedule.created'), 'success'); done() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const toggle = useMutation({
    mutationFn: ({ id, enabled }: { id: string; enabled: boolean }) => updateSchedule(id, { enabled }),
    onSuccess: done,
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const approve = useMutation({
    mutationFn: ({ id, recipients }: { id: string; recipients: string[] }) => approveScheduleRecipients(id, recipients),
    onSuccess: () => { toast(t('schedule.approved'), 'success'); done() },
    onError: (e) => toast(translateError(e), 'error'),
  })
  const remove = useMutation({
    mutationFn: (id: string) => deleteSchedule(id),
    onSuccess: () => { toast(t('schedule.deleted'), 'success'); done() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const when = (s: { frequency: ScheduleFrequency; weekday: number | null; month_day: number | null; send_hour: number }) => {
    const at = `${String(s.send_hour).padStart(2, '0')}:00`

    return s.frequency === 'daily' ? t('schedule.whenDaily', { at }) : s.frequency === 'weekly' ? t('schedule.whenWeekly', { day: t(`schedule.weekday.${s.weekday}`), at }) : t('schedule.whenMonthly', { day: s.month_day, at })
  }

  return (
    <Modal open={share !== null} onClose={onClose} title={share ? t('schedule.title', { name: share.name }) : ''} size="lg" footer={<Button disabled={list.length === 0 || list.length > 20} loading={add.isPending} onClick={() => add.mutate()} data-testid="schedule-add">{t('schedule.add')}</Button>}>
      <div className="space-y-4" data-testid="schedule-dialog">
        <Hint text={t('schedule.hint')} />

        {(data?.schedules ?? []).length > 0 && (
          <ul className="space-y-1.5" data-testid="schedule-list">
            {(data?.schedules ?? []).map((s) => (
              <li key={s.id} data-testid={`schedule-${s.id}`} data-enabled={s.enabled} className="flex flex-wrap items-center gap-2 rounded-lg bg-[var(--color-surface-muted)] px-2.5 py-1.5">
                <span className="t-small min-w-0 flex-1">
                  <strong>{t(`schedule.frequency.${s.frequency}`)}</strong> · {when(s)}
                  <span className="t-caption block">{t('schedule.to', { count: s.recipients.length })}{s.next_run_at ? ` · ${t('schedule.next', { when: formatLastSeen(s.next_run_at, i18n.language) })}` : ''}{s.attach ? ` · ${s.attach === 'xlsx' ? 'Excel' : 'CSV'}` : ''}{s.last_status === 'stopped' ? ` · ${t('schedule.stopped')}` : ''}</span>
                  {(s.pending ?? []).length > 0 && (
                    <span className="mt-1 flex flex-wrap items-center gap-1" data-testid={`schedule-pending-${s.id}`}>
                      <span className="t-caption">{t('schedule.pending', { count: s.pending.length })}</span>
                      {s.pending.map((address) => <span key={address} dir="ltr" className="rounded-full bg-[var(--status-warn-bg)] px-2 py-0.5 text-[0.75rem] font-medium text-[var(--status-warn-ink)]">{address}</span>)}
                      <Button size="sm" variant="secondary" loading={approve.isPending} data-testid={`schedule-approve-${s.id}`} onClick={() => approve.mutate({ id: s.id, recipients: s.pending })}>{t('schedule.approve')}</Button>
                    </span>
                  )}
                </span>
                <label className="flex cursor-pointer items-center gap-1.5 text-[0.875rem]">
                  <input type="checkbox" role="switch" checked={s.enabled} data-testid={`schedule-enabled-${s.id}`} onChange={(e) => toggle.mutate({ id: s.id, enabled: e.target.checked })} className="size-4 accent-[var(--brand)]" />
                  {s.enabled ? t('schedule.on') : t('schedule.off')}
                </label>
                <Button size="icon" variant="ghost" aria-label={t('common.delete')} icon={<Trash2 className="size-4" />} data-testid={`schedule-delete-${s.id}`} onClick={() => remove.mutate(s.id)} />
              </li>
            ))}
          </ul>
        )}

        <div className="grid gap-3 sm:grid-cols-3">
          <ChoiceSelect label={t('schedule.every')} value={frequency} data-testid="schedule-frequency" onChange={(e) => setFrequency(e.target.value as ScheduleFrequency)}>
            {(['daily', 'weekly', 'monthly'] as const).map((f) => <option key={f} value={f}>{t(`schedule.frequency.${f}`)}</option>)}
          </ChoiceSelect>
          {frequency === 'weekly' && (
            <ChoiceSelect inline label={t('schedule.onWeekday')} value={weekday} data-testid="schedule-weekday" onChange={(e) => setWeekday(e.target.value)}>
              {WEEKDAYS.map((d) => <option key={d} value={d}>{t(`schedule.weekday.${d}`)}</option>)}
            </ChoiceSelect>
          )}
          {frequency === 'monthly' && (
            <ChoiceSelect label={t('schedule.onDay')} value={monthDay} data-testid="schedule-monthday" onChange={(e) => setMonthDay(e.target.value)}>
              {Array.from({ length: 28 }, (_, i) => i + 1).map((d) => <option key={d} value={d}>{d}</option>)}
            </ChoiceSelect>
          )}
          <ChoiceSelect label={t('schedule.atHour')} value={hour} data-testid="schedule-hour" onChange={(e) => setHour(e.target.value)}>
            {Array.from({ length: 24 }, (_, h) => h).map((h) => <option key={h} value={h}>{String(h).padStart(2, '0')}:00</option>)}
          </ChoiceSelect>
        </div>

        <Textarea label={t('emailDelivery.recipients')} hint={t('schedule.recipientsHint')} dir="ltr" rows={2} value={recipients} onChange={(e) => setRecipients(e.target.value)} data-testid="schedule-recipients" />
        {!share?.has_password && (
          <OptionChips label={t('schedule.attach')} value={attach} testId="schedule-attach" onChange={(k) => setAttach(k === 'xlsx' || k === 'csv' ? k : '')}
            options={[{ key: '', label: t('schedule.attachNone') }, { key: 'xlsx', label: 'Excel' }, { key: 'csv', label: 'CSV' }]} />
        )}
        <Textarea label={t('emailDelivery.message')} rows={2} value={message} onChange={(e) => setMessage(e.target.value)} />
      </div>
    </Modal>
  )
}

/** One saved layout: tap to start from it; rename, copy or remove it without leaving the form. */
function LayoutChip({ layout, onApply, onDelete }: { layout: ReportLayoutTemplate; onApply: () => void; onDelete: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [renaming, setRenaming] = useState(false)
  const [draft, setDraft] = useState(layout.name)
  const refresh = () => void queryClient.invalidateQueries({ queryKey: ['report-layouts'] })
  const rename = useMutation({
    mutationFn: () => renameLayout(layout.id, draft.trim()),
    onSuccess: () => { toast(t('share.layouts.renamed'), 'success'); setRenaming(false); refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })
  const copy = useMutation({
    mutationFn: () => duplicateLayout(layout.id),
    onSuccess: () => { toast(t('share.layouts.copied'), 'success'); refresh() },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  if (renaming) {
    return (
      <form className="inline-flex items-center gap-1" onSubmit={(e) => { e.preventDefault(); if (draft.trim()) rename.mutate() }}>
        <Input aria-label={t('share.layouts.rename')} value={draft} maxLength={120} onChange={(e) => setDraft(e.target.value)} data-testid="share-layout-name" autoFocus />
        <Button size="sm" type="submit" disabled={!draft.trim()} loading={rename.isPending} data-testid="share-layout-rename-save">{t('common.save')}</Button>
      </form>
    )
  }

  return (
    <span className="inline-flex max-w-64 items-center rounded-full bg-[var(--color-chrome-fill)]">
      <button type="button" title={layout.name} data-testid="share-layout-apply" onClick={onApply} className="pressable min-w-0 truncate rounded-full px-2.5 py-0.5 text-[0.875rem] font-medium">{layout.name}</button>
      <button type="button" aria-label={t('share.layouts.rename')} title={t('share.layouts.rename')} data-testid="share-layout-rename" onClick={() => { setDraft(layout.name); setRenaming(true) }} className="pressable px-1 text-[var(--color-ink-subtle)]"><Pencil className="size-3.5" aria-hidden /></button>
      <button type="button" aria-label={t('share.layouts.copy')} title={t('share.layouts.copy')} data-testid="share-layout-copy" disabled={copy.isPending} onClick={() => copy.mutate()} className="pressable px-1 text-[var(--color-ink-subtle)]"><CopyPlus className="size-3.5" aria-hidden /></button>
      <button type="button" aria-label={t('common.delete')} data-testid="share-layout-delete" onClick={onDelete} className="pressable px-1.5 text-[var(--color-ink-subtle)] hover:text-[var(--color-danger)]">×</button>
    </span>
  )
}
