import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { apiGet, apiPost } from '@/lib/api'

/** One campaign that buys leads nobody qualifies: what happened, why, the action, who decides it, what came of it. */
export interface AdviceRow {
  level: 'campaign' | 'source' | 'ad' | 'budget'
  /** The campaign's uuid, the source's family or the ad's uuid: what the recommended action's signal points at. */
  subject: { id: string; name: string; platform: string | null }
  /** Where the budget would go (a budget row only): the strongest campaign. */
  to?: { id: string; name: string; platform: string | null; rate: number | null }
  what: { leads: number; qualified: number; rate: number | null; base: number | null }
  why: 'low_quality'
  action: 'pause_campaign' | 'review_source' | 'shift_budget'
  metric: string
  recommended: { id: string; status: 'proposed' | 'approved' | 'executed'; proposed_by: string | null; decided_by: string | null; executed_by: string | null; baseline: number | null; after: number | null } | null
  /** What the server measures it on (the lead column the shared contract counts); null when the item cannot be measured. */
  scope: { kind: 'source' | 'campaign' | 'ad'; ref: string } | null
  /** The leads the row counted, opened in the lead list over the same period (its lead figure is that list's length). */
  href: string
  state: 'advice' | 'waiting' | 'done'
}

export function useCampaignAdvice(range: { date_from?: string; date_to?: string }) {
  return useQuery({
    queryKey: ['campaign-advice', range],
    queryFn: () => apiGet<{ advice: AdviceRow[] }>('/campaigns/advice', { ...range, days: range.date_from ? undefined : 30 }).then((r) => r.advice),
  })
}

/** The one step this list owns: proposing. Approving, carrying out and measuring are the shared list's, so a decision has one home. */
export function useAdviceStep() {
  const queryClient = useQueryClient()
  const done = () => queryClient.invalidateQueries({ queryKey: ['campaign-advice'] })

  return {
    propose: useMutation({
      mutationFn: (v: { ref: string; action: string; reason: string; metric: string; scope: { kind: string; ref: string } }) => apiPost('/recommended-actions', { signal_kind: 'recommendation', signal_ref: v.ref, reason: v.reason, action: v.action, metric: v.metric, scope_kind: v.scope.kind, scope_ref: v.scope.ref }),
      onSuccess: () => {
        void done()
        void queryClient.invalidateQueries({ queryKey: ['recommended-actions'] })
      },
    }),
  }
}

/** One ad's advice: why, the numbers behind it and how sure they are. It only advises; nothing is changed by it. */
export interface AdRecommendation {
  ad: { id: string; name: string; platform: string | null }
  reason: 'low_quality' | 'spend_without_qualified' | 'strong_quality' | 'fatigue'
  action: 'review_ad' | 'keep_ad' | 'refresh_creative'
  confidence: 'low' | 'medium' | 'high'
  evidence: { key: string; value: number | string }[]
  href: string
}

export function useAdRecommendations(days: number) {
  return useQuery({
    queryKey: ['ad-recommendations', days],
    queryFn: () => apiGet<{ ad_recommendations: AdRecommendation[] }>('/campaigns/advice', { days }).then((r) => r.ad_recommendations ?? []),
  })
}
