import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Badge, Button, Input, Modal } from '@/components/ui'
import { fetchLeads } from '@/features/leads'
import { fetchShareProposals, proposeShareOnWhatsapp, type ProposalState } from '@/features/reportWhatsapp'
import type { ReportShare } from '@/features/reportShares'
import { useApiError } from '@/hooks/useApiError'
import { useUi } from '@/stores/ui'

const TONE: Record<ProposalState, 'warning' | 'neutral' | 'success' | 'danger'> = { awaiting: 'warning', rejected: 'neutral', sent: 'success', failed: 'danger' }

/**
 * Suggest sending the link to a customer on WhatsApp. Choosing a customer only writes a proposal that waits for a
 * person's decision in the automation history; nothing is sent here. Each proposal shows where it stands.
 */
export function ShareWhatsappProposal({ share, onClose }: { share: ReportShare | null; onClose: () => void }) {
  const { t } = useTranslation()
  const toast = useUi((s) => s.toast)
  const translateError = useApiError()
  const queryClient = useQueryClient()
  const [term, setTerm] = useState('')
  const query = term.trim()

  const found = useQuery({
    queryKey: ['share-wa-leads', query],
    queryFn: () => fetchLeads({ search: query, per_page: 6 }),
    enabled: share !== null && query.length >= 2,
  })
  const proposals = useQuery({
    queryKey: ['share-wa-proposals', share?.id],
    queryFn: () => fetchShareProposals(share!.id),
    enabled: share !== null,
  })

  const propose = useMutation({
    mutationFn: (lead: string) => proposeShareOnWhatsapp(share!.id, lead),
    onSuccess: (result) => {
      void queryClient.invalidateQueries({ queryKey: ['share-wa-proposals', share?.id] })
      toast(result.proposal.created ? t('share.waProposal.created') : t('share.waProposal.exists'), 'success')
      setTerm('')
    },
    onError: (caught) => toast(translateError(caught), 'error'),
  })

  const rows = (proposals.data?.proposals ?? []).slice(0, 4)

  return (
    <Modal open={share !== null} onClose={onClose} title={share ? t('share.waProposal.title', { name: share.name }) : ''} size="sm">
      <div className="space-y-2.5" data-testid="share-wa-proposal">
        <Input label={t('share.waProposal.search')} value={term} onChange={(e) => setTerm(e.target.value)} data-testid="share-wa-search" />
        {query.length >= 2 && (
          <div className="flex flex-wrap gap-1" data-testid="share-wa-results">
            {(found.data?.data ?? []).map((lead) => (
              <Button key={lead.id} size="sm" variant="outline" className="max-w-40 truncate" title={lead.full_name} loading={propose.isPending && propose.variables === lead.id} onClick={() => propose.mutate(lead.id)} data-testid={`share-wa-pick-${lead.id}`}>
                {lead.full_name}
              </Button>
            ))}
            {found.isSuccess && found.data.data.length === 0 && <span className="t-caption">—</span>}
          </div>
        )}
        {rows.length > 0 && (
          <ul className="space-y-1" data-testid="share-wa-list">
            {rows.map((row) => (
              <li key={row.id} className="flex items-center justify-between gap-2" data-testid={`share-wa-${row.id}`} data-state={row.state}>
                <span className="t-caption min-w-0 truncate" title={row.lead.name ?? ''}>{row.lead.name ?? '—'}</span>
                <Badge tone={TONE[row.state]}>{t(`share.waProposal.state.${row.state}`)}</Badge>
              </li>
            ))}
          </ul>
        )}
        <p className="t-caption" title={t('share.waProposal.note')}>{t('share.waProposal.hint')}</p>
      </div>
    </Modal>
  )
}
