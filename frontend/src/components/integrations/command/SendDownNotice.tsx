import { AlertTriangle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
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
