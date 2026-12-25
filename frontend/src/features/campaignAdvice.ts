import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { apiGet, apiPost } from '@/lib/api'

export interface AdviceSide { leads: number; qualified: number; rate: number | null }

/** One campaign that buys leads nobody qualifies: what happened, why, the action, who decides it, what came of it. */
export interface AdviceRow {
  campaign: { id: string; name: string; platform: string }
  what: { leads: number; qualified: number; rate: number | null; base: number | null }
  why: 'low_quality'
  action: 'pause_campaign'
  metric: string
  recommended: { id: string; status: 'proposed' | 'approved' | 'executed'; proposed_by: string | null; decided_by: string | null; executed_by: string | null; baseline: number | null; after: number | null } | null
  state: 'advice' | 'waiting' | 'done'
  impact: { since: string; before: AdviceSide; after: AdviceSide } | null
}

export function useCampaignAdvice(range: { date_from?: string; date_to?: string }) {
  return useQuery({
    queryKey: ['campaign-advice', range],
    queryFn: () => apiGet<{ advice: AdviceRow[] }>('/campaigns/advice', { ...range, days: range.date_from ? undefined : 30 }).then((r) => r.advice),
  })
}

/** The steps of the shared contract: propose, approve, carry out. Each one only records; the pause itself is made on the campaign. */
export function useAdviceStep() {
  const queryClient = useQueryClient()
  const done = () => queryClient.invalidateQueries({ queryKey: ['campaign-advice'] })

  return {
    propose: useMutation({
      mutationFn: (v: { campaignId: string; reason: string; metric: string }) => apiPost('/recommended-actions', { signal_kind: 'recommendation', signal_ref: v.campaignId, reason: v.reason, action: 'pause_campaign', metric: v.metric }),
      onSuccess: done,
    }),
    approve: useMutation({ mutationFn: (id: string) => apiPost(`/recommended-actions/${id}/approve`), onSuccess: done }),
    execute: useMutation({ mutationFn: (id: string) => apiPost(`/recommended-actions/${id}/execute`), onSuccess: done }),
  }
}
