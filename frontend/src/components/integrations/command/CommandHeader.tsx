import { useTranslation } from 'react-i18next'
import { MetricStrip, type MetricItem } from '@/components/ui'
import type { CommandSummary } from '@/features/integrationCommand'
import { isToday, parseISO } from 'date-fns'
import { formatClock, formatLastSeen, formatNumber } from '@/lib/format'

/** The strip's cell is narrow: today shows the clock alone (the label says what it is), any other day its short relative form. */
const lastValue = (iso: string, lang: string) => (isToday(parseISO(iso)) ? formatClock(iso) : formatLastSeen(iso, lang))

export type HeaderTarget = 'ready' | 'connected' | 'last' | 'received' | 'attention'

/**
 * The page's answer in one strip: is it receiving, how many channels are connected, when something last got in, how many leads arrived
 * and what needs a person. "Connected" and "receiving" are different facts, so the first figure measures the second, and it is a dash
 * (never 0%) while nothing is connected. Each figure opens exactly the rows that make its number.
 */
export function CommandHeader({ summary, days, onOpen, active }: { summary: CommandSummary; days: number; onOpen: (target: HeaderTarget) => void; active?: HeaderTarget | null }) {
  const { t, i18n } = useTranslation()
  const ready = summary.readiness
  const item = (key: HeaderTarget, value: MetricItem['value'], tone: MetricItem['tone'], hint: string, label: string): MetricItem => ({ key, label: active === key ? `● ${label}` : label, value, tone, hint, onClick: () => onOpen(key) })

  return (
    <MetricStrip testId="command-header" items={[
      item('ready', ready === null ? null : `${ready}%`, ready === null ? 'neutral' : ready >= 80 ? 'good' : ready >= 40 ? 'warn' : 'bad', t('icmd.header.readyTip'), t('icmd.header.ready')),
      item('connected', `${formatNumber(summary.connected, i18n.language)}/${formatNumber(summary.total, i18n.language)}`, summary.connected > 0 ? 'good' : 'neutral', t('icmd.header.connectedTip'), t('icmd.header.connected')),
      item('last', summary.lastSuccessAt ? lastValue(summary.lastSuccessAt, i18n.language) : null, summary.lastSuccessAt ? 'good' : 'neutral', t('icmd.header.lastTip'), t('icmd.header.last')),
      item('received', summary.received === null ? null : formatNumber(summary.received, i18n.language), summary.received ? 'good' : 'neutral', t('icmd.header.receivedTip'), t('icmd.header.received', { n: days })),
      item('attention', summary.attention > 0 ? formatNumber(summary.attention, i18n.language) : t('ihub.allGood'), summary.attention > 0 ? 'bad' : 'good', t('icmd.header.attentionTip'), t('icmd.header.attention')),
    ]} />
  )
}
