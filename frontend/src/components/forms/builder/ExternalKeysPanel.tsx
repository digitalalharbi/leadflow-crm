import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Check, Copy, Globe, KeyRound, Plus, ShieldOff, X } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Hint } from '@/components/boards/Hint'
import { Button, ErrorState, Input, Skeleton } from '@/components/ui'
import { ApiError } from '@/lib/api'
import { createFormKey, externalSnippets, fetchFormKeys, revokeFormKey, type FormPublicKeyInfo, type MadeFormKey } from '@/features/hub'
import { useApiError } from '@/hooks/useApiError'
import { formatRelative } from '@/lib/format'
import { useUi } from '@/stores/ui'

const apiRoot = () => new URL(import.meta.env.VITE_API_URL ?? '/api/v1', window.location.origin).toString()

/**
 * The keys of this form on a website the customer owns. Each key opens ONE form, from the origins it lists; the page's key and the
 * server's signing secret are shown once, when the key is made, and never again — only its first characters stay.
 */
export function ExternalKeysPanel({ formId, canEdit, published }: { formId: string; canEdit: boolean; published: boolean }) {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const [making, setMaking] = useState(false)
  const [name, setName] = useState('')
  const [origin, setOrigin] = useState('')
  const [origins, setOrigins] = useState<string[]>([])
  const [problem, setProblem] = useState<string | null>(null)
  const [made, setMade] = useState<MadeFormKey | null>(null)
  const [asking, setAsking] = useState<string | null>(null)
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['form-keys', formId], queryFn: () => fetchFormKeys(formId) })

  const reset = () => { setMaking(false); setName(''); setOrigin(''); setOrigins([]); setProblem(null) }

  const create = useMutation({
    mutationFn: () => createFormKey(formId, { name: name.trim(), origins }),
    onSuccess: (result) => { void queryClient.invalidateQueries({ queryKey: ['form-keys', formId] }); setMade(result); reset() },
    onError: (caught) => {
      if (caught instanceof ApiError && caught.errors?.origins) setProblem(t('hub.keys.badOrigin'))
      else toast(translateError(caught), 'error')
    },
  })

  const revoke = useMutation({
    mutationFn: (id: string) => revokeFormKey(formId, id),
    onSuccess: () => { setAsking(null); void queryClient.invalidateQueries({ queryKey: ['form-keys', formId] }); toast(t('hub.keys.revoked'), 'success') },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const copy = (text: string) => { void navigator.clipboard?.writeText(text).then(() => toast(t('tracking.copied'), 'success')) }
  const addOrigin = () => {
    const v = origin.trim().toLowerCase()
    if (v && !origins.includes(v)) setOrigins([...origins, v])
    setOrigin('')
  }

  return (
    <section className="space-y-3" data-testid="external-keys">
      <div className="flex items-center justify-between gap-2">
        <h3 className="inline-flex items-center gap-1.5 font-extrabold"><KeyRound className="size-4" aria-hidden />{t('hub.keys.title')}<Hint text={t('hub.keys.hint')} /></h3>
        {canEdit && !making && <Button size="sm" variant="secondary" icon={<Plus className="size-4" />} onClick={() => { setMade(null); setMaking(true) }} data-testid="new-key">{t('hub.keys.new')}</Button>}
      </div>

      {!published && <p className="t-caption text-[var(--color-warning)]" data-testid="keys-unpublished">{t('hub.keys.publishFirst')}</p>}

      {making && (
        <div className="space-y-2 rounded-2xl border border-[var(--color-line)] p-3" data-testid="key-composer">
          <Input label={t('hub.keys.name')} value={name} maxLength={120} onChange={(e) => setName(e.target.value)} data-testid="key-name" />
          <div>
            <div className="flex items-end gap-2">
              <Input containerClassName="flex-1" label={t('hub.keys.origins')} dir="ltr" placeholder="https://www.example.com" value={origin} error={problem ?? undefined}
                onChange={(e) => { setOrigin(e.target.value); setProblem(null) }} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addOrigin() } }} data-testid="key-origin" />
              <Button size="sm" variant="secondary" icon={<Plus className="size-4" />} onClick={addOrigin} disabled={!origin.trim()} aria-label={t('hub.keys.addOrigin')} data-testid="key-add-origin" />
            </div>
            {origins.length > 0 && (
              <ul className="mt-2 flex flex-wrap gap-1.5" data-testid="key-origin-list">
                {origins.map((o) => (
                  <li key={o} className="inline-flex max-w-full items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] ps-2.5 pe-1 text-[0.8125rem]" dir="ltr">
                    <span className="truncate" title={o}>{o}</span>
                    <button type="button" className="pressable grid size-5 place-items-center rounded-full" aria-label={t('common.delete')} onClick={() => setOrigins(origins.filter((x) => x !== o))}><X className="size-3" /></button>
                  </li>
                ))}
              </ul>
            )}
          </div>
          <div className="flex gap-2">
            <Button size="sm" loading={create.isPending} disabled={!name.trim()} onClick={() => { if (origin.trim()) addOrigin(); create.mutate() }} data-testid="key-create">{t('hub.keys.create')}</Button>
            <Button size="sm" variant="ghost" onClick={reset}>{t('common.cancel')}</Button>
          </div>
        </div>
      )}

      {made && <MadeKey made={made} onCopy={copy} onDone={() => setMade(null)} />}

      {isLoading ? <Skeleton className="h-20" /> : isError ? <ErrorState onRetry={() => void refetch()} /> : (data ?? []).length === 0 ? (
        !making && <p className="text-[0.9375rem] text-[var(--color-ink-subtle)]" data-testid="keys-empty">{t('hub.keys.empty')}</p>
      ) : (
        <ul className="grid gap-2 sm:grid-cols-2" data-testid="key-list">
          {data!.map((k) => <KeyCard key={k.id} k={k} lang={i18n.language} canEdit={canEdit} asking={asking === k.id} loading={revoke.isPending} onAsk={() => setAsking(k.id)} onRevoke={() => revoke.mutate(k.id)} />)}
        </ul>
      )}
    </section>
  )
}

function KeyCard({ k, lang, canEdit, asking, loading, onAsk, onRevoke }: { k: FormPublicKeyInfo; lang: string; canEdit: boolean; asking: boolean; loading: boolean; onAsk: () => void; onRevoke: () => void }) {
  const { t } = useTranslation()
  const live = k.status === 'active'

  return (
    <li className={`min-w-0 rounded-2xl border border-[var(--color-line)] p-3 ${live ? '' : 'opacity-60'}`} data-testid={`key-${k.id}`} data-state={k.status}>
      <div className="flex items-center justify-between gap-2">
        <span className="min-w-0 truncate font-extrabold" title={k.name}>{k.name}</span>
        <span className="shrink-0 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem] font-bold" dir="ltr">{k.prefix}…</span>
      </div>
      <ul className="mt-1.5 flex flex-wrap gap-1" dir="ltr">
        {k.origins.length === 0 ? <li className="text-[0.8125rem] text-[var(--color-ink-subtle)]" dir="auto">{t('hub.keys.serverOnly')}</li>
          : k.origins.map((o) => <li key={o} className="inline-flex max-w-full items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 text-[0.75rem]"><Globe className="size-3 shrink-0" aria-hidden /><span className="truncate" title={o}>{o}</span></li>)}
      </ul>
      <p className="mt-1.5 text-[0.8125rem] text-[var(--color-ink-subtle)]" data-testid={`key-stats-${k.id}`}>
        {t('hub.keys.accepted', { n: k.accepted })} · {t('hub.keys.refused', { n: k.refused })}{k.last_used_at ? ` · ${formatRelative(k.last_used_at, lang)}` : ''}
      </p>
      {canEdit && live && (asking
        ? <Button size="sm" className="mt-2" variant="danger" loading={loading} icon={<ShieldOff className="size-4" />} onClick={onRevoke} data-testid={`key-confirm-${k.id}`}>{t('hub.keys.confirmRevoke')}</Button>
        : <Button size="sm" className="mt-2" variant="ghost" icon={<ShieldOff className="size-4" />} onClick={onAsk} data-testid={`key-revoke-${k.id}`}>{t('hub.keys.revoke')}</Button>)}
    </li>
  )
}

/** The one time the key and the secret are on the screen. Leaving it forgets them. */
function MadeKey({ made, onCopy, onDone }: { made: MadeFormKey; onCopy: (text: string) => void; onDone: () => void }) {
  const { t } = useTranslation()
  const snippets = externalSnippets(apiRoot(), made.public_key)
  const row = (label: string, value: string, id: string) => (
    <div className="flex items-center gap-2">
      <span className="t-caption w-20 shrink-0">{label}</span>
      <code className="min-w-0 flex-1 truncate rounded-lg bg-[var(--color-surface-muted)] px-2 py-1 text-[0.8125rem]" dir="ltr" title={value} data-testid={`made-${id}`}>{value}</code>
      <Button size="sm" variant="secondary" icon={<Copy className="size-4" />} aria-label={t('tracking.copy')} onClick={() => onCopy(value)} data-testid={`copy-${id}`} />
    </div>
  )

  return (
    <div className="space-y-2 rounded-2xl border-2 border-[var(--brand)] p-3" data-testid="made-key">
      <p className="inline-flex items-center gap-1.5 font-extrabold text-[var(--brand-text)]"><Check className="size-4" aria-hidden />{t('hub.keys.madeOnce')}</p>
      {row(t('hub.keys.publicKey'), made.public_key, 'public')}
      {row(t('hub.keys.secret'), made.signing_secret, 'secret')}
      <div className="flex flex-wrap gap-2">
        <Button size="sm" variant="secondary" icon={<Copy className="size-4" />} onClick={() => onCopy(snippets.page)} data-testid="copy-page-snippet">{t('hub.keys.copyPage')}</Button>
        <Button size="sm" variant="secondary" icon={<Copy className="size-4" />} onClick={() => onCopy(snippets.webhook)} data-testid="copy-webhook">{t('hub.keys.copyWebhook')}</Button>
        <Button size="sm" onClick={onDone} data-testid="made-done">{t('hub.keys.done')}</Button>
      </div>
    </div>
  )
}
