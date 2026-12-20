import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { platformColor } from '@/components/charts'
import type { ChartPoint, DashboardData } from '@/types/api'
import { FunnelBoard } from './FunnelBoard'

/** Where each stage's leads are listed: "reached this stage" is not "is in this stage", so the links say the same as the bars. */
const TARGET: Record<string, string> = {
  total: '/leads',
  contacted: '/leads?status[]=contacted&status[]=qualified&status[]=appointment&status[]=won',
  replied: '/leads?replied=1',
  qualified: '/leads?qualification_status=qualified',
  appointment: '/leads?status[]=appointment&status[]=won',
  won: '/leads?status[]=won',
}

/** The funnel board over the dashboard payload: the same component and the same arithmetic in the dashboard and the reports. */
export function DashboardFunnel({ funnel, byPlatform }: { funnel: DashboardData['funnel']; byPlatform?: ChartPoint[] }) {
  const { t } = useTranslation()
  const [source, setSource] = useState('')

  return (
    <FunnelBoard
      testId="conversion-funnel"
      stages={funnel.map((s) => ({ key: s.key, label: t(`funnel.${s.key}`), count: s.count, href: TARGET[s.key] ?? '/leads' }))}
      sources={(byPlatform ?? []).filter((p) => p.count > 0).slice(0, 6).map((p) => ({ key: p.key, label: t(`platforms.${p.key}`, { defaultValue: p.key }), color: platformColor(p.key), count: p.count }))}
      activeSource={source}
      onSourceChange={setSource}
    />
  )
}
