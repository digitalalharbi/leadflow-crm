import { useQuery } from '@tanstack/react-query'
import { Ban, Clock3, MoonStar, Plug } from 'lucide-react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { ChannelFunnelBoard } from '@/components/communications/ChannelFunnelBoard'
import { ChannelStateStrip } from '@/components/whatsapp/ChannelStateStrip'
import { WhatsappReviewQueue } from '@/components/whatsapp/WhatsappReviewQueue'
import { WhatsappTemplateGallery } from '@/components/whatsapp/WhatsappTemplateGallery'
import { WhatsappTemplatesPanel } from '@/components/whatsapp/WhatsappTemplatesPanel'
import { BoardCard, BoardGrid, Skeleton, buttonClasses } from '@/components/ui'
import { fetchChannels } from '@/features/communications'
import { fetchWhatsappSettings } from '@/features/conversations'
import { ApiError } from '@/lib/api'
import { NoAccessNote } from '@/components/whatsapp/NoAccessNote'

/**
 * WhatsApp as one place: where the channel stands (the server's own state), the rules a send meets and why a template
 * is asked for, what became of what was sent, the templates and what waits for a person's review. It rebuilds the
 * experience around the existing channel backend; nothing here sends, and setting the channel up stays in integrations.
 */
export function WhatsappCentre() {
  const { t } = useTranslation()
  const channels = useQuery({ queryKey: ['communication-channels'], queryFn: fetchChannels, staleTime: 60_000 })
  const settings = useQuery({ queryKey: ['whatsapp-settings'], queryFn: fetchWhatsappSettings, retry: false })

  if (channels.isLoading) return <Skeleton className="h-40" />
  const wa = channels.data?.whatsapp
  const rules = channels.data?.rules
  const notConnected = !wa || wa.state === 'not_connected' || wa.state === 'awaiting_credentials'
  // Only a person who may see the settings gets the step strip; for the rest the server's answer is a 403 and the strip is simply absent.
  const hidden = settings.error instanceof ApiError && settings.error.status === 403

  return (
    <div className="min-w-0 space-y-3" data-testid="whatsapp-centre">
      {notConnected ? (
        <BoardCard
          testId="wa-connect"
          tone="warn"
          icon={Plug}
          title={t('waCentre.connect.title')}
          what={t('waCentre.connect.what')}
          decision={t('waCentre.connect.decision')}
          foot={<Link to="/integrations" className={buttonClasses('primary', 'sm')} data-testid="wa-connect-open">{t('waCentre.connect.open')}</Link>}
        />
      ) : (
        <section className="min-w-0 rounded-[var(--radius-card)] border border-[var(--color-line)] bg-[var(--color-surface)] p-3" data-testid="wa-state">
          {settings.data && !hidden ? (
            <ChannelStateStrip state={settings.data.channel_state ?? 'not_configured'} last4={settings.data.wsla_token_last4} hasToken={settings.data.has_wsla_token} />
          ) : (
            <div className="space-y-2">
              <p className="text-sm text-[var(--color-ink-muted)]">{t(`channels.state.${wa.state}`)}</p>
              {hidden && <NoAccessNote what={t('whatsapp.settingsName')} testId="wa-settings-no-access" />}
            </div>
          )}
        </section>
      )}

      {rules && (
        <BoardGrid testId="wa-rules" min="16rem">
          <BoardCard
            testId="wa-rule-window"
            icon={Clock3}
            tone="good"
            title={t('waCentre.window.title')}
            what={t('waCentre.window.what', { hours: rules.whatsapp_window_hours })}
            decision={rules.template_only_outside_window ? t('waCentre.window.template') : t('waCentre.window.free')}
          />
          <BoardCard
            testId="wa-rule-optout"
            icon={Ban}
            tone="neutral"
            title={t('waCentre.optOut.title')}
            what={t('waCentre.optOut.what')}
            decision={t('waCentre.optOut.decision')}
          />
          <BoardCard
            testId="wa-rule-quiet"
            icon={MoonStar}
            tone={rules.quiet_hours.enabled ? 'good' : 'neutral'}
            title={t('waCentre.quiet.title')}
            what={rules.quiet_hours.enabled ? t('waCentre.quiet.on', { start: rules.quiet_hours.start ?? '—', end: rules.quiet_hours.end ?? '—' }) : t('waCentre.quiet.off')}
            decision={t('waCentre.quiet.decision')}
          />
        </BoardGrid>
      )}

      <ChannelFunnelBoard channel="whatsapp" />
      <WhatsappTemplatesPanel />
      <WhatsappTemplateGallery />
      <WhatsappReviewQueue />
    </div>
  )
}
