import { AlertTriangle, CheckCircle2, Inbox, KeyRound, MailX } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { formatLastSeen } from '@/lib/format'
import { cn } from '@/lib/cn'
import type { MailboxHealth } from '@/features/mailbox'

/** An access token lives about an hour; the bar reads against that. */
const TOKEN_WINDOW_MINUTES = 60

type Tone = 'good' | 'warn' | 'bad' | 'idle'

const TONE: Record<Tone, string> = {
  good: 'text-[var(--color-success)]',
  warn: 'text-[var(--color-warning)]',
  bad: 'text-[var(--color-danger)]',
  idle: 'text-[var(--color-ink-muted)]',
}

const BAR: Record<Tone, string> = {
  good: 'bg-[var(--color-success)]',
  warn: 'bg-[var(--color-warning)]',
  bad: 'bg-[var(--color-danger)]',
  idle: 'bg-[var(--color-line)]',
}

/** How fresh the last read is: a mailbox read every five minutes that has not been read for an hour has a problem. */
export function syncTone(health: MailboxHealth, now = Date.now()): Tone {
  if (health.failures > 0 || health.next_attempt_at) return 'bad'
  if (!health.last_synced_at) return 'idle'
  const minutes = (now - new Date(health.last_synced_at).getTime()) / 60_000
  return minutes <= 15 ? 'good' : minutes <= 60 ? 'warn' : 'bad'
}

/**
 * Token, last read and the day's replies in one strip.
 *
 * Three small gauges instead of a paragraph: how long the access token has left (it renews by itself while the grant
 * stands, so an expired one on a renewable grant is calm, not red), how recently the mailbox was read, and what came
 * through today. Nothing is shown as zero that was never measured: a mailbox not read yet shows a dash.
 */
export function MailboxHealthStrip({ health, reconnect, lang }: { health: MailboxHealth; reconnect: boolean; lang: string }) {
  const { t } = useTranslation()
  const now = Date.now()

  const left = health.token_expires_at ? Math.round((new Date(health.token_expires_at).getTime() - now) / 60_000) : null
  const tokenTone: Tone = reconnect || !health.renewable ? 'bad' : left === null ? 'idle' : left > 10 ? 'good' : 'warn'
  const tokenFill = reconnect || left === null ? 0 : Math.max(left > 0 ? 6 : 0, Math.min(100, (left / TOKEN_WINDOW_MINUTES) * 100))
  const tokenText = reconnect
    ? t('mailbox.health.expired')
    : left === null
      ? '—'
      : left > 0
        ? t('mailbox.health.tokenLeft', { count: left })
        : t('mailbox.health.renews')
  const tokenHint = reconnect ? t('mailbox.health.tokenDead') : health.renewable ? t('mailbox.health.tokenHint') : t('mailbox.health.noRefresh')

  const sync = syncTone(health, now)
  const syncText = health.next_attempt_at ? t('mailbox.health.retrying') : health.last_synced_at ? formatLastSeen(health.last_synced_at, lang) : '—'

  return (
    <div className="grid grid-cols-3 gap-px overflow-hidden rounded-[var(--radius-panel)] bg-[var(--color-line)] text-[0.8125rem]" data-testid="mailbox-health">
      <div className="min-w-0 bg-[var(--color-surface)] p-2" title={tokenHint} data-testid="mailbox-health-token" data-tone={tokenTone}>
        <div className={cn('flex items-center gap-1', TONE[tokenTone])}>
          <KeyRound className="size-3.5 shrink-0" aria-hidden />
          <span className="truncate tabular">{tokenText}</span>
        </div>
        <div className="mt-1.5 h-1 overflow-hidden rounded-full bg-[var(--color-surface-muted)]" aria-hidden>
          <div className={cn('h-full rounded-full', BAR[tokenTone])} style={{ width: `${tokenFill}%` }} />
        </div>
      </div>

      <div className="min-w-0 bg-[var(--color-surface)] p-2" title={t('mailbox.lastSync')} data-testid="mailbox-health-sync" data-tone={sync}>
        <div className={cn('flex items-center gap-1', TONE[sync])}>
          {sync === 'bad' ? <AlertTriangle className="size-3.5 shrink-0" aria-hidden /> : <CheckCircle2 className="size-3.5 shrink-0" aria-hidden />}
          <span className="truncate tabular">{syncText}</span>
        </div>
        <div className="mt-1.5 flex gap-0.5" aria-hidden>
          {[0, 1, 2, 3].map((i) => (
            <span key={i} className={cn('h-1 flex-1 rounded-full', sync === 'good' ? BAR.good : sync === 'warn' && i < 2 ? BAR.warn : sync === 'bad' && i < 1 ? BAR.bad : BAR.idle)} />
          ))}
        </div>
      </div>

      <div className="min-w-0 bg-[var(--color-surface)] p-2" title={t('mailbox.health.today')} data-testid="mailbox-health-today">
        <div className="flex items-center gap-2">
          <span className="flex items-center gap-1 text-[var(--color-ink)]" title={t('mailbox.replies')}>
            <Inbox className="size-3.5 shrink-0" aria-hidden />
            <span className="tabular" data-testid="mailbox-health-replies">{health.replies_today}</span>
          </span>
          {health.bounces_today > 0 && (
            <span className="flex items-center gap-1 text-[var(--color-danger)]" title={t('mailbox.health.bounces')} data-testid="mailbox-health-bounces">
              <MailX className="size-3.5 shrink-0" aria-hidden />
              <span className="tabular">{health.bounces_today}</span>
            </span>
          )}
        </div>
        <div className="mt-1.5 h-1 overflow-hidden rounded-full bg-[var(--color-surface-muted)]" aria-hidden>
          <div className={cn('h-full rounded-full', health.bounces_today > 0 ? BAR.bad : BAR.good)} style={{ width: `${Math.min(100, (health.replies_today + health.bounces_today) * 20)}%` }} />
        </div>
      </div>
    </div>
  )
}
