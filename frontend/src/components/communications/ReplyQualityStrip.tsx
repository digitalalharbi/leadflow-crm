import { useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { can, useAuth } from '@/stores/auth'
import { MetricStrip } from '@/components/ui'
import { coverageLink, fetchContactCoverage } from '@/features/contactCoverage'
import { formatNumber } from '@/lib/format'

/**
 * How well the team answers, over the same cohort the reports read: reply rate, first reply, and who is still waiting.
 * The figures come from the server's ContactMetrics (one definition); each opens the leads it counts. A person who may
 * not read reports (403) or a workspace with no data sees nothing here rather than an error or a zero.
 */
export function ReplyQualityStrip() {
  const { t, i18n } = useTranslation()
  const lang = i18n.language
  // The report behind it needs analytics: a role without it never makes the call, and the screen simply has no strip.
  const allowed = can.has(useAuth((u) => u.user), 'analytics.view')
  const q = useQuery({ queryKey: ['contact-coverage', 'inbox'], queryFn: () => fetchContactCoverage({}), retry: false, enabled: allowed })
  const m = allowed ? q.data?.metrics : undefined
  if (!m?.reply_rate) return null

  const num = (v: number) => formatNumber(v, lang)
  const period = { from: q.data?.period.from, to: q.data?.period.to }
  const minutes = m.first_reply_minutes.median
  const first = minutes === null ? '—' : minutes < 60 ? `${num(Math.round(minutes))} ${t('coverage.min')}` : `${num(Math.round((minutes / 60) * 10) / 10)} ${t('coverage.hour')}`
  const reason = (r: string | null) => (r ? t(`coverage.reason.${r}`) : undefined)

  return (
    <MetricStrip
      className="mb-3"
      testId="reply-quality"
      items={[
        { key: 'rq-rate', label: t('coverage.replyRate'), value: m.reply_rate.value === null ? '—' : `${num(m.reply_rate.value)}%`, hint: reason(m.reply_rate.reason) ?? t('coverage.replyHint', { days: m.reply_rate.window_days }), href: coverageLink('cohort_replied', period) },
        { key: 'rq-first', label: t('coverage.firstReply'), value: first, hint: reason(m.first_reply_minutes.reason) ?? t('coverage.sample', { count: m.first_reply_minutes.sample }) },
        { key: 'rq-wait', label: t('coverage.unanswered'), value: m.reply_rate.reason ? '—' : num(m.unanswered.count), tone: m.unanswered.count > 0 ? 'bad' : 'neutral', href: coverageLink('cohort_unanswered', period) },
      ]}
    />
  )
}
