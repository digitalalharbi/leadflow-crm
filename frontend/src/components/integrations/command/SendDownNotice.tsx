import { AlertTriangle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { formatRelative } from '@/lib/format'
import type { HubChannel } from '@/features/integrationHub'

/**
 * A connected channel whose real sends are refused: the reason, how many failed, whose move it is and what is stopped meanwhile.
 * Everything comes from the server's reading of the last sends; nothing here is a guess.
 */
export function SendDownNotice({ down }: { down: NonNullable<HubChannel['send_down']> }) {
  const { t } = useTranslation()
  const stopped = down.holds.rules + down.holds.campaigns

  return (
    <div className="flex flex-wrap items-center gap-2 rounded-xl border border-[var(--color-danger)]/30 bg-[var(--color-danger)]/5 p-3 text-[0.875rem]" role="alert" data-testid="send-down">
      <AlertTriangle size={16} className="shrink-0 text-[var(--color-danger)]" aria-hidden />
      <span className="font-semibold" data-testid="send-down-reason">{t(`icmd.sendDown.group.${down.group}`, { defaultValue: t('icmd.sendDown.group.other') })}</span>
      <span className="text-[var(--color-ink-muted)]">{t('icmd.sendDown.failed', { n: down.failures })}</span>
      {stopped > 0 && <span className="rounded-full bg-black/5 px-2 py-0.5" data-testid="send-down-holds">{t('icmd.sendDown.holds', { rules: down.holds.rules, campaigns: down.holds.campaigns })}</span>}
      {down.actor && down.actor !== 'none' && <span className="rounded-full border border-current/20 px-2 py-0.5" data-testid="send-down-actor">{t(`icmd.sendDown.actor.${down.actor}`)}</span>}
    </div>
  )
}

/** A source that is read or pushed to, and is not current: when the last read that counted finished, why, whose move it is. */
export function SyncNotice({ sync }: { sync: NonNullable<HubChannel['sync']> }) {
  const { t, i18n } = useTranslation()

  return (
    <div className="flex flex-wrap items-center gap-2 rounded-xl border border-[var(--color-danger)]/30 bg-[var(--color-danger)]/5 p-3 text-[0.875rem]" role="alert" data-testid="sync-notice">
      <AlertTriangle size={16} className="shrink-0 text-[var(--color-danger)]" aria-hidden />
      <span className="font-semibold" data-testid="sync-reason">{t(`icmd.sync.reason.${sync.reason}`, { defaultValue: t('icmd.sync.reason.other') })}</span>
      <span className="text-[var(--color-ink-muted)]" data-testid="sync-last">{sync.last_success_at ? t('icmd.sync.last', { when: formatRelative(sync.last_success_at, i18n.language) }) : t('icmd.sync.never')}</span>
      {sync.unresolved_rows > 0 && <span className="rounded-full bg-black/5 px-2 py-0.5" data-testid="sync-rows">{t('icmd.sync.rows', { n: sync.unresolved_rows })}</span>}
      {sync.actor && <span className="rounded-full border border-current/20 px-2 py-0.5" data-testid="sync-actor">{t(`icmd.sendDown.actor.${sync.actor}`)}</span>}
    </div>
  )
}

/** Email that goes out but whose replies have nowhere to land: "no replies" is then a gap in the measure, not a result. */
export function ReceiveNotice() {
  const { t } = useTranslation()

  return (
    <div className="flex flex-wrap items-center gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-muted)] p-3 text-[0.875rem]" data-testid="receive-notice">
      <AlertTriangle size={16} className="shrink-0 text-[var(--color-ink-muted)]" aria-hidden />
      <span className="font-semibold">{t('icmd.receive.none')}</span>
      <span className="rounded-full border border-current/20 px-2 py-0.5">{t('icmd.sendDown.actor.owner')}</span>
    </div>
  )
}
