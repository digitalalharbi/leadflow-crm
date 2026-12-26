import { apiGet, apiPost } from '@/lib/api'

export type ProposalState = 'awaiting' | 'rejected' | 'sent' | 'failed'

export interface ShareProposal {
  id: string
  lead: { id: string | null; name: string | null }
  state: ProposalState
  at: string | null
}

export const fetchShareProposals = (shareId: string) => apiGet<{ proposals: ShareProposal[] }>(`/report-shares/${shareId}/whatsapp`)

/** Writes a proposal that waits for a person's decision in the automation history. It sends nothing. */
export const proposeShareOnWhatsapp = (shareId: string, lead: string) =>
  apiPost<{ proposal: { id: string; result: string; created: boolean } }>(`/report-shares/${shareId}/whatsapp`, { lead })
