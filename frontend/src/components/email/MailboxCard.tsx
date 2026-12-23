import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { AlertTriangle, CheckCircle2, Inbox, Link2Off, Mail, Plug, RefreshCw, Send, UserRound } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { useUi } from '@/stores/ui'
import { useApiError } from '@/hooks/useApiError'
import { formatLastSeen } from '@/lib/format'
import { cn } from '@/lib/cn'
import {
  authorizeMailbox, disconnectConnection, disconnectMailbox, mailboxQuery, syncConnection, syncMailbox, testMailbox,
  type MailboxConnection, type MailboxProvider, type MailboxRow,
} from '@/features/mailbox'
import { MailboxHealthStrip } from '@/components/email/MailboxHealthStrip'
import { Badge, Button, Card, CardBody, CardHeader, Skeleton } from '@/components/ui'

const MARK: Record<MailboxProvider, string> = { gmail: '#EA4335', outlook: '#0A64AD' }

/**
 * The workspace's own Gmail or Outlook, connected by approving on the provider's screen.
 *
 * Two tiles for the workspace's shared mailbox, one at a time: connecting the second lets go of the first. Below them,
 * the mailboxes people connected for themselves, so an admin sees every connection and how healthy it is. A tile shows the address, whether it is working, and the three things worth doing: send a test, read
 * replies now, disconnect. Nothing here asks for a password or a token; when the platform has no app set up the tile
 * says whose move it is.
 */
export function MailboxCard() {
  const { t, i18n } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const { data, isLoading } = useQuery(mailboxQuery)

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['mailbox'] })
    void queryClient.invalidateQueries({ queryKey: ['email-settings'] })
    void queryClient.invalidateQueries({ queryKey: ['email-capability'] })
    void queryClient.invalidateQueries({ queryKey: ['integration-health'] })
  }

  const connect = useMutation({
    mutationFn: authorizeMailbox,
    // The provider's own consent screen; it brings the person back to this page with the result in the address.
    onSuccess: ({ url }) => window.location.assign(url),
    onError: (e) => toast(translateError(e), 'error'),
  })
  const test = useMutation({
    mutationFn: testMailbox,
    onSuccess: (r) => { refresh(); toast(t('mailbox.testSent', { email: r.sent_to }), 'success') },
    onError: (e) => { refresh(); toast(translateError(e), 'error') },
  })
  const sync = useMutation({
    mutationFn: syncMailbox,
    onSuccess: (r) => { refresh(); toast(t('mailbox.synced', { count: r.recorded }), 'success') },
    onError: (e) => { refresh(); toast(translateError(e), 'error') },
  })
  const disconnect = useMutation({
    mutationFn: disconnectMailbox,
    onSuccess: () => { refresh(); toast(t('mailbox.disconnected'), 'success') },
    onError: (e) => toast(translateError(e), 'error'),
  })
  const syncOne = useMutation({
    mutationFn: (id: string) => syncConnection(id),
    onSuccess: (r) => { refresh(); toast(t('mailbox.synced', { count: r.recorded }), 'success') },
    onError: (e) => { refresh(); toast(translateError(e), 'error') },
  })
  const letGo = useMutation({
    mutationFn: (id: string) => disconnectConnection(id),
    onSuccess: () => { refresh(); toast(t('mailbox.disconnected'), 'success') },
    onError: (e) => toast(translateError(e), 'error'),
  })

  if (isLoading || !data) {
    return <Card><CardBody><Skeleton className="h-24" /></CardBody></Card>
  }

  const personal = (data.mailboxes ?? []).filter((m) => m.kind === 'personal')

  return (
    <Card data-testid="mailbox-card">
      <CardHeader
        title={<span className="flex items-center gap-2"><Inbox className="size-4 text-[var(--color-ink-muted)]" />{t('mailbox.title')}</span>}
      />
      <CardBody className="space-y-3">
        <div className="grid gap-3 sm:grid-cols-2">
          {data.providers.map((row) => (
            <Tile
              key={row.key}
              row={row}
              connection={(data.mailboxes ?? []).find((m) => m.kind === 'workspace' && m.provider === row.key && m.address === row.address)}
              active={data.active === row.key}
              lang={i18n.language}
              busy={{ connect: connect.isPending && connect.variables === row.key, test: test.isPending, sync: sync.isPending, disconnect: disconnect.isPending }}
              onConnect={() => connect.mutate(row.key)}
              onTest={() => test.mutate(row.key)}
              onSync={() => sync.mutate(row.key)}
              onDisconnect={() => disconnect.mutate(row.key)}
            />
          ))}
        </div>
        {personal.length > 0 && (
          <div className="grid gap-3 sm:grid-cols-2" data-testid="mailbox-personal">
            {personal.map((m) => (
              <PersonalTile
                key={m.id}
                mailbox={m}
                lang={i18n.language}
                syncing={syncOne.isPending && syncOne.variables === m.id}
                onSync={() => syncOne.mutate(m.id)}
                onDisconnect={() => letGo.mutate(m.id)}
              />
            ))}
          </div>
        )}
      </CardBody>
    </Card>
  )
}

function Tile({ row, connection, active, lang, busy, onConnect, onTest, onSync, onDisconnect }: {
  row: MailboxRow
  connection?: MailboxConnection
  active: boolean
  lang: string
  busy: { connect: boolean; test: boolean; sync: boolean; disconnect: boolean }
  onConnect: () => void
  onTest: () => void
  onSync: () => void
  onDisconnect: () => void
}) {
  const { t } = useTranslation()
  const tone = row.needs_reconnect ? 'danger' : row.connected ? (active ? 'success' : 'neutral') : 'neutral'
  const state = row.needs_reconnect ? 'reconnect' : row.connected ? 'connected' : row.platform_configured ? 'idle' : 'platform'

  return (
    <div
      data-testid={`mailbox-${row.key}`}
      className={cn('flex min-w-0 flex-col gap-2 rounded-[var(--radius-card)] border p-3', row.needs_reconnect ? 'border-[var(--color-danger)]/40' : 'border-[var(--color-line)]')}
    >
      <div className="flex items-center justify-between gap-2">
        <span className="flex min-w-0 items-center gap-2">
          <Mail className="size-4 shrink-0" style={{ color: MARK[row.key] }} aria-hidden />
          <span className="truncate font-semibold">{t(`mailbox.name.${row.key}`)}</span>
        </span>
        <Badge tone={tone} testId={`mailbox-state-${row.key}`}>{t(`mailbox.state.${state}`)}</Badge>
      </div>

      {row.address && (
        <p dir="ltr" className="truncate text-start font-mono text-[0.875rem]" title={row.address}>{row.address}</p>
      )}

      {row.connected && (
        <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-[0.875rem] text-[var(--color-ink-muted)]">
          <span className="flex items-center gap-1" title={t('mailbox.sends')}><Send className="size-3.5" aria-hidden />{row.sends}</span>
          <span className="flex items-center gap-1" title={t('mailbox.replies')}><Inbox className="size-3.5" aria-hidden />{row.replies}</span>
          {row.last_synced_at && (
            <span className="flex items-center gap-1" title={t('mailbox.lastSync')}><CheckCircle2 className="size-3.5" aria-hidden />{formatLastSeen(row.last_synced_at, lang)}</span>
          )}
        </div>
      )}

      {connection && <MailboxHealthStrip health={connection.health} reconnect={row.needs_reconnect} lang={lang} />}

      {row.last_error && (
        <p className="flex items-center gap-1.5 text-[0.875rem] text-[var(--color-danger)]" title={t(`mailbox.error.${row.last_error}`, { defaultValue: row.last_error })}>
          <AlertTriangle className="size-3.5 shrink-0" aria-hidden />
          <span className="truncate">{t(`mailbox.error.${row.last_error}`, { defaultValue: row.last_error })}</span>
        </p>
      )}

      <div className="mt-auto flex flex-wrap items-center gap-2 pt-1">
        {row.connected && !row.needs_reconnect ? (
          <>
            <Button size="sm" variant="outline" loading={busy.test} onClick={onTest} icon={<Send className="size-3.5" />} data-testid={`mailbox-test-${row.key}`}>{t('mailbox.test')}</Button>
            <Button size="sm" variant="outline" loading={busy.sync} onClick={onSync} icon={<RefreshCw className="size-3.5" />} data-testid={`mailbox-sync-${row.key}`}>{t('mailbox.sync')}</Button>
            <Button size="sm" variant="ghost" loading={busy.disconnect} onClick={onDisconnect} icon={<Link2Off className="size-3.5" />} data-testid={`mailbox-disconnect-${row.key}`}>{t('mailbox.disconnect')}</Button>
          </>
        ) : (
          <span title={row.platform_configured ? undefined : t('mailbox.platformHint')}>
            <Button
              size="sm"
              loading={busy.connect}
              disabled={!row.platform_configured}
              onClick={onConnect}
              icon={<Plug className="size-3.5" />}
              data-testid={`mailbox-connect-${row.key}`}
            >
              {row.needs_reconnect ? t('mailbox.reconnect') : t('mailbox.connect')}
            </Button>
          </span>
        )}
      </div>
    </div>
  )
}

/** A mailbox a person connected for themselves: whose it is, how healthy it is, and the two things worth doing. */
function PersonalTile({ mailbox, lang, syncing, onSync, onDisconnect }: {
  mailbox: MailboxConnection
  lang: string
  syncing: boolean
  onSync: () => void
  onDisconnect: () => void
}) {
  const { t } = useTranslation()

  return (
    <div
      data-testid={`mailbox-personal-${mailbox.id}`}
      className={cn('flex min-w-0 flex-col gap-2 rounded-[var(--radius-card)] border p-3', mailbox.needs_reconnect ? 'border-[var(--color-danger)]/40' : 'border-[var(--color-line)]')}
    >
      <div className="flex items-center justify-between gap-2">
        <span className="flex min-w-0 items-center gap-2">
          <Mail className="size-4 shrink-0" style={{ color: MARK[mailbox.provider] }} aria-hidden />
          <span dir="ltr" className="truncate text-start font-mono text-[0.875rem]" title={mailbox.address ?? undefined}>{mailbox.address}</span>
        </span>
        <Badge tone={mailbox.needs_reconnect ? 'danger' : 'neutral'}>
          <span className="flex max-w-28 items-center gap-1 truncate" title={mailbox.owner?.name}>
            <UserRound className="size-3 shrink-0" aria-hidden />{mailbox.owner?.name ?? t('mailbox.personal')}
          </span>
        </Badge>
      </div>
      <MailboxHealthStrip health={mailbox.health} reconnect={mailbox.needs_reconnect} lang={lang} />
      <div className="flex flex-wrap items-center gap-2">
        {mailbox.connected && !mailbox.needs_reconnect && (
          <Button size="sm" variant="outline" loading={syncing} onClick={onSync} icon={<RefreshCw className="size-3.5" />}>{t('mailbox.sync')}</Button>
        )}
        <Button size="sm" variant="ghost" onClick={onDisconnect} icon={<Link2Off className="size-3.5" />}>{t('mailbox.disconnect')}</Button>
      </div>
    </div>
  )
}
