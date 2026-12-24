/**
 * The tabs of a shared report. A section belongs to exactly one tab, and a tab shows only when one of its
 * sections is in this report (allowed by the owner and ready), so a reader never meets an empty tab.
 */
export const SHARED_TABS = ['summary', 'campaigns', 'sources', 'pages', 'quality', 'team', 'details'] as const
export type SharedTab = (typeof SHARED_TABS)[number]

const TAB_OF: Record<string, SharedTab> = {
  kpi_volume: 'summary', kpi_cost: 'summary', kpi_revenue: 'summary', funnel: 'summary', trend: 'summary', comparison: 'summary',
  decision_metrics: 'summary', insights: 'summary', recommendations: 'summary', statement: 'summary',
  platforms: 'campaigns', campaigns: 'campaigns', attribution: 'campaigns', marketing_sales: 'campaigns', exec_marketing: 'campaigns',
  sources: 'sources', tracking_health: 'sources',
  landing_pages: 'pages', forms: 'pages',
  quality: 'quality', qualification: 'quality', interested: 'quality', visits: 'quality', reservations: 'quality',
  sales_intel: 'quality', sales_breakdown: 'quality', loss_reasons: 'quality', exec_sales: 'quality',
  team: 'team',
}

/** A section nobody placed yet lands in details instead of disappearing. */
export function tabOf(section: string): SharedTab {
  return TAB_OF[section] ?? 'details'
}

/** The tabs this report has, in reading order. */
export function tabsFor(sections: string[]): SharedTab[] {
  const have = new Set(sections.map(tabOf))

  return SHARED_TABS.filter((tab) => have.has(tab))
}
