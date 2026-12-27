import { useQueryClient } from '@tanstack/react-query'
import { Card, CardBody } from '@/components/ui'
import { ConversationCard } from '@/components/lead/ConversationCard'
import { FollowUpPlanCard } from '@/components/lead/FollowUpPlanCard'
import { HandoffBriefCard } from '@/components/lead/HandoffBriefCard'
import { PersonReservations } from '@/components/lead/PersonReservations'
import { InterestCard } from '@/components/lead/InterestCard'
import { FormAnswers } from '@/components/leads/FormAnswers'
import { IntelligenceStrip } from '@/components/lead/IntelligenceStrip'
import { LeadBrief } from '@/components/lead/LeadBrief'
import { JourneyTimeline } from '@/components/lead/JourneyTimeline'
import { PersonSales } from '@/components/lead/PersonSales'
import { LeadWorkBoard } from '@/components/lead/LeadWorkBoard'
import { SourceChain } from '@/components/lead/SidePanels'
import { QualificationRulesRead } from '@/components/leads/QualificationRulesRead'
import type { LeadDetailResponse } from '@/features/leads'
import { useAuth } from '@/stores/auth'

/**
 * Everything about a lead that is not the next thing to do: loaded only when the rep opens the details
 * sheet, as a chunk of its own — the timeline, the charts-adjacent panels and the longer cards stay off
 * the first paint of a screen whose job is to get a rep onto the phone.
 */
export default function LeadSecondary({ data, onContact }: { data: LeadDetailResponse; onContact?: () => void }) {
  const queryClient = useQueryClient()
  const { lead } = data
  const revenueHidden = Boolean(useAuth((s) => s.user)?.hidden_data?.includes('revenue'))

  return (
    <div className="space-y-3" data-testid="lead-secondary">
      <LeadBrief lead={lead} appointments={data.appointments} revenueHidden={revenueHidden} />
      {data.handoff && <HandoffBriefCard brief={data.handoff} compact />}
      <IntelligenceStrip intelligence={data.intelligence} />
      <PersonReservations leadId={lead.id} />
      <ConversationCard leadId={lead.id} conversation={data.conversation} />
      <InterestCard lead={lead} />
      <PersonSales leadId={lead.id} />
      <FormAnswers lead={lead} />
      {data.follow_up && <FollowUpPlanCard leadId={lead.id} plan={data.follow_up} onChanged={() => void queryClient.invalidateQueries({ queryKey: ['lead', lead.id] })} />}
      <LeadWorkBoard leadId={lead.id} appointments={data.appointments} calls={data.calls} onContact={onContact} />
      <SourceChain lead={lead} />
      <QualificationRulesRead projectId={lead.project?.id} titled />
      <Card>
        <CardBody>
          <JourneyTimeline leadId={lead.id} />
        </CardBody>
      </Card>
    </div>
  )
}
