import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Clock, Mail, MessageCircle, MoonStar, Sparkles } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { Hint } from '@/components/boards/Hint'
import { OptionChips } from '@/components/boards/FilterChips'
import { Drawer, ErrorState, Skeleton } from '@/components/ui'
import { fetchMessageTemplates } from '@/features/conversations'
import { AUTO_KINDS, fetchAutoReplies, saveAutoReplies, type AutoChannel, type AutoKind, type AutoReplySettings } from '@/features/inbox'
import { useApiError } from '@/hooks/useApiError'
import { cn } from '@/lib/cn'
import { useUi } from '@/stores/ui'

const CHANNELS: AutoChannel[] = ['whatsapp', 'email']
const ICON = { first_reply: Sparkles, out_of_hours: MoonStar } as const

/**
 * The two automatic answers of the inbox, set with chips: for each, which channel answers and which saved message
 * it says. Turned on only with a message chosen; nothing here reaches a customer except through the same sender a
 * person uses, once per conversation, and never after somebody on the team has written.
 */
export function AutoRepliesDrawer({ onClose }: { onClose: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()

  const settings = useQuery({ queryKey: ['inbox-auto-replies'], queryFn: fetchAutoReplies })
  const whatsapp = useQuery({ queryKey: ['message-templates', 'whatsapp'], queryFn: () => fetchMessageTemplates(false, 'whatsapp') })
  const email = useQuery({ queryKey: ['message-templates', 'email'], queryFn: () => fetchMessageTemplates(false, 'email') })
  const templates: Record<AutoChannel, { id: string; name: string }[]> = { whatsapp: whatsapp.data?.templates ?? [], email: email.data?.templates ?? [] }

  const save = useMutation({
    mutationFn: (payload: Parameters<typeof saveAutoReplies>[0]) => saveAutoReplies(payload),
    onSuccess: (next) => {
      queryClient.setQueryData(['inbox-auto-replies'], next)
      toast(t('common.saved'), 'success')
    },
    onError: (e) => toast(translateError(e), 'error'),
  })

  const data: AutoReplySettings | undefined = settings.data
  const setRule = (kind: AutoKind, channel: AutoChannel, rule: { enabled?: boolean; template_id?: string | null }) =>
    save.mutate({ rules: { [kind]: { [channel]: rule } } })

  return (
    <Drawer open size="md" onClose={onClose} testId="auto-replies" title={t('inbox.auto.title')}>
      {settings.isError ? (
        <ErrorState message={translateError(settings.error)} onRetry={() => void settings.refetch()} />
      ) : !data ? (
        <Skeleton className="h-48" />
      ) : (
        <div className="space-y-3">
          {AUTO_KINDS.map((kind) => {
            const Icon = ICON[kind]
            const needsHours = kind === 'out_of_hours' && !data.working_hours.configured

            return (
              <section key={kind} className="rounded-[var(--radius-card)] border border-[var(--color-line)] p-3" data-testid={`auto-${kind}`}>
                <h3 className="mb-2 flex items-center gap-2 font-semibold">
                  <Icon className="size-4 text-[var(--brand-text)]" aria-hidden />
                  {t(`inbox.auto.${kind}`)}
                  <Hint text={t(`inbox.auto.${kind}_hint`)} />
                  {needsHours && (
                    <span className="ms-auto inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2 py-0.5 text-[0.75rem] font-medium text-[var(--color-warning)]" title={t('inbox.auto.needsHours')} data-testid="auto-needs-hours">
                      <Clock className="size-3" aria-hidden />{t('inbox.auto.noHours')}
                    </span>
                  )}
                </h3>

                <div className="space-y-2">
                  {CHANNELS.map((channel) => {
                    const rule = data.rules[kind][channel]
                    const ChannelIcon = channel === 'email' ? Mail : MessageCircle

                    return (
                      <div key={channel} className="flex flex-wrap items-center gap-2" data-testid={`auto-${kind}-${channel}`}>
                        <button
                          type="button"
                          role="switch"
                          aria-checked={rule.enabled}
                          disabled={save.isPending || (!rule.enabled && !rule.template_id)}
                          title={!rule.template_id ? t('inbox.auto.chooseFirst') : undefined}
                          onClick={() => setRule(kind, channel, { enabled: !rule.enabled })}
                          data-testid={`auto-${kind}-${channel}-switch`}
                          className={cn(
                            'pressable inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-[0.8125rem] font-semibold disabled:opacity-50',
                            rule.enabled ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]',
                          )}
                        >
                          <ChannelIcon className="size-4" aria-hidden />
                          {t(`inbox.channel_${channel}`)}
                        </button>
                        {templates[channel].length === 0 ? (
                          <span className="text-[0.8125rem] text-[var(--color-ink-subtle)]">{t('inbox.auto.noTemplates')}</span>
                        ) : (
                          <OptionChips
                            label={t('inbox.auto.template')}
                            testId={`auto-${kind}-${channel}-template`}
                            value={rule.template_id ?? ''}
                            onChange={(id) => setRule(kind, channel, { template_id: id || null, ...(id ? {} : { enabled: false }) })}
                            options={templates[channel].map((tpl) => ({ key: tpl.id, label: tpl.name }))}
                          />
                        )}
                      </div>
                    )
                  })}
                </div>
              </section>
            )
          })}

          <div className="flex flex-wrap items-center gap-2">
            <button
              type="button"
              role="switch"
              aria-checked={data.respect_quiet_hours}
              onClick={() => save.mutate({ respect_quiet_hours: !data.respect_quiet_hours })}
              data-testid="auto-quiet"
              className={cn('pressable inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-[0.8125rem] font-semibold', data.respect_quiet_hours ? 'bg-[var(--brand)] text-[var(--brand-ink)]' : 'bg-[var(--color-chrome-fill)] text-[var(--color-ink-muted)]')}
            >
              <MoonStar className="size-4" aria-hidden />{t('inbox.auto.quiet')}
            </button>
            <Hint text={data.quiet_hours.enabled ? t('inbox.auto.quietOn', { start: data.quiet_hours.start, end: data.quiet_hours.end }) : t('inbox.auto.quietOff')} />
          </div>

          <div className="flex flex-wrap gap-1.5" data-testid="auto-last-7" aria-label={t('inbox.auto.last7')}>
            {(['sent', 'waiting', 'stopped', 'skipped'] as const).map((key) => (
              <span key={key} className="inline-flex items-center gap-1.5 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-0.5 text-[0.8125rem]" data-testid={`auto-last-${key}`}>
                <span className="text-[var(--color-ink-muted)]">{t(`inbox.auto.result_${key}`)}</span>
                <span className="tabular font-semibold">{data.last_7_days[key] ?? '—'}</span>
              </span>
            ))}
          </div>
        </div>
      )}
    </Drawer>
  )
}
