import { useQuery } from '@tanstack/react-query'
import { History } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Skeleton } from '@/components/ui'
import { Hint } from '@/components/boards/Hint'
import { fetchRevisions, type LinkRevision } from '@/features/tracking'
import { formatRelative } from '@/lib/format'

const FIELD_ORDER = ['destination_url', 'destination_type', 'wa_number', 'wa_text', 'is_active', 'name', 'utm_campaign', 'utm_source', 'utm_medium', 'channel']

const show = (v: unknown) => (v === null || v === undefined || v === '' ? '—' : typeof v === 'boolean' ? (v ? '✓' : '✕') : typeof v === 'object' ? JSON.stringify(v) : String(v))

/** What was changed on a link, newest first. The log says out loud that an edit never rewrites what was already counted. */
export function LinkRevisionsPanel({ linkId }: { linkId: string }) {
  const { t, i18n } = useTranslation()
  const { data, isLoading } = useQuery({ queryKey: ['tracking-link-revisions', linkId], queryFn: () => fetchRevisions(linkId) })

  return (
    <section data-testid="link-revisions" className="space-y-2">
      <h4 className="flex items-center gap-1.5 text-[1rem] font-extrabold"><History className="size-4" aria-hidden />{t('linkCentre.edit.log')}<Hint text={t('linkCentre.edit.futureOnly')} /></h4>
      {isLoading ? <Skeleton className="h-16" /> : (data?.revisions.length ?? 0) === 0 ? <p className="t-caption text-[var(--color-ink-subtle)]">{t('linkCentre.edit.empty')}</p> : (
        <ol className="space-y-1.5">
          {data!.revisions.map((r) => <Row key={r.id} r={r} lang={i18n.language} />)}
        </ol>
      )}
    </section>
  )
}

function Row({ r, lang }: { r: LinkRevision; lang: string }) {
  const { t } = useTranslation()
  const after = Object.keys(r.changes.after ?? {})
  const keys = [...FIELD_ORDER.filter((k) => after.includes(k)), ...after.filter((k) => !FIELD_ORDER.includes(k))].slice(0, 3)

  return (
    <li className="rounded-xl bg-[var(--color-surface-muted)] px-3 py-2" data-testid={`revision-${r.revision}`}>
      <div className="flex items-center justify-between gap-2 text-[0.9375rem]">
        <span className="font-bold">{t(`linkCentre.edit.action.${r.action}`)}</span>
        <span className="text-[var(--color-ink-subtle)]">{[r.by, formatRelative(r.at, lang)].filter(Boolean).join(' · ')}</span>
      </div>
      {r.action !== 'created' && keys.map((k) => (
        <p key={k} className="mt-1 flex min-w-0 items-center gap-1 text-[0.8125rem] text-[var(--color-ink-muted)]" dir="ltr">
          <span className="shrink-0 font-mono">{k}</span>
          <span className="min-w-0 truncate" title={show(r.changes.before?.[k])}>{show(r.changes.before?.[k])}</span>
          <span aria-hidden>→</span>
          <span className="min-w-0 truncate font-semibold" title={show(r.changes.after?.[k])}>{show(r.changes.after?.[k])}</span>
        </p>
      ))}
      {r.reason && <p className="mt-1 truncate text-[0.8125rem]" title={r.reason}>{r.reason}</p>}
    </li>
  )
}
