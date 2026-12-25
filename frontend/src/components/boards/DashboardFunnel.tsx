import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { formatMoneyCompact } from '@/lib/format'
import { platformColor } from '@/components/charts'
import type { ChartPoint, DashboardData } from '@/types/api'
import { FunnelBoard } from './FunnelBoard'

/** Where each stage's leads are listed: "reached this stage" is not "is in this stage", so the links say the same as the bars. */
const TARGET: Record<string, string> = {
  total: '/leads',
  // The card counts everyone reached (a stamp, a reply or a moved stage), so it opens that same list, not four stage names.
  contacted: '/leads?funnel=contacted',
  replied: '/leads?replied=1',
  qualified: '/leads?qualification_status=qualified',
  appointment: '/leads?status[]=appointment&status[]=won',
  won: '/leads?status[]=won',
}

const scoped = (href: string, projectId?: string) => (projectId ? `${href}${href.includes('?') ? '&' : '?'}project_id=${projectId}` : href)

/** The funnel board over the dashboard payload: the same component and the same arithmetic in the dashboard and the reports. */
export function DashboardFunnel({ funnel, byPlatform, spend, projectId }: {
  funnel: DashboardData['funnel']
  byPlatform?: ChartPoint[]
  /** What the period's costed campaigns spent; absent (null) shows no cost at all, never a free stage. */
  spend?: number | null
  /** Narrows every stage link to one project, so the count on the stage is the list it opens. */
  projectId?: string
}) {
  const { t, i18n } = useTranslation()
  const [source, setSource] = useState('')

  return (
    <FunnelBoard
      testId="conversion-funnel"
      stages={funnel.map((s) => ({ key: s.key, label: t(`funnel.${s.key}`), count: s.count, href: scoped(TARGET[s.key] ?? '/leads', projectId), cost: spend != null && spend > 0 && s.count > 0 ? formatMoneyCompact(spend / s.count, 'SAR', i18n.language) : null }))}
      sources={(byPlatform ?? []).filter((p) => p.count > 0).slice(0, 6).map((p) => ({ key: p.key, label: t(`platforms.${p.key}`, { defaultValue: p.key }), color: platformColor(p.key), count: p.count }))}
      activeSource={source}
      onSourceChange={setSource}
    />
  )
}
