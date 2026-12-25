import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { CalendarCheck, Handshake, ListChecks, PhoneCall } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { BoardCard, BoardGrid } from '@/components/ui'
import { OpportunityCard } from '@/components/lead/OpportunityCard'
import { AppointmentsPanel, CallsPanel } from '@/components/lead/SidePanels'
import { LeadTasks } from '@/components/leads/LeadTasks'
import type { Tone } from '@/components/visual/tones'
import { fetchOpportunity } from '@/features/realEstate'
import { fetchTasks } from '@/features/tasks'
import { formatDateTime } from '@/lib/format'
import type { LeadAppointment, LeadCall } from '@/types/api'

type Section = 'opportunity' | 'appointments' | 'tasks' | 'communication'

/**
 * The lead's work in one board: opportunity, appointments, tasks and communication as four cards
 * (what stands, then what to do next), and the one the rep opens below them. A card is the tab, so
 * nothing is stacked: four blocks that used to sit one under another are one place.
 */
export function LeadWorkBoard({ leadId, version, appointments, calls, onContact }: {
  leadId: string
  version?: number
  appointments: LeadAppointment[]
  calls: LeadCall[]
  /** Moves the rep to the message composer. */
  onContact?: () => void
}) {
  const { t, i18n } = useTranslation()
  const lang = i18n.language

  const opportunity = useQuery({ queryKey: ['opportunity', leadId, version], queryFn: () => fetchOpportunity(leadId), retry: false })
  const tasks = useQuery({ queryKey: ['tasks', 'lead', leadId], queryFn: () => fetchTasks({ lead: leadId, bucket: 'open' }) })

  const o = opportunity.data?.template ? opportunity.data : null
  const nextVisit = appointments
    .filter((a) => a.scheduled_at && !a.is_past && a.status !== 'cancelled')
    .toSorted((a, b) => String(a.scheduled_at).localeCompare(String(b.scheduled_at)))[0]
  const openTasks = tasks.data
  const overdue = openTasks?.filter((task) => task.overdue).length ?? 0
  const lastCall = calls[0]
  const missed = lastCall ? lastCall.status === 'no_answer' || lastCall.status === 'failed' : false
  const nextStep = o?.milestones?.find((m) => m.applies && m.at === null)?.key

  const cards: Array<{ key: Section; icon: LucideIcon; title: string; tone: Tone; what: string; whatValue?: string | number | null; decision: string }> = []

  if (o) {
    cards.push({
      key: 'opportunity',
      icon: Handshake,
      title: t('realEstate.title'),
      // An opportunity from before the template can lack the priority and the value block altogether.
      tone: o.priority?.level === 'high' ? 'good' : o.priority?.level ? 'brand' : 'neutral',
      what: t(`realEstate.priority.${o.priority?.level ?? 'unrated'}`),
      whatValue: o.value?.expected != null ? new Intl.NumberFormat(lang).format(o.value.expected) : '—',
      decision: nextStep ? t(`realEstate.milestone.${nextStep}`) : '—',
    })
  }

  cards.push(
    {
      key: 'appointments',
      icon: CalendarCheck,
      title: t('leadView.appointments'),
      tone: nextVisit ? 'good' : 'neutral',
      what: nextVisit?.scheduled_at ? formatDateTime(nextVisit.scheduled_at, lang) : t('leadView.noAppointments'),
      whatValue: appointments.length || null,
      decision: nextVisit ? t(`visits.status.${nextVisit.status}`, { defaultValue: nextVisit.status }) : t('leadView.appointment'),
    },
    {
      key: 'tasks',
      icon: ListChecks,
      title: t('tasks.title'),
      tone: overdue > 0 ? 'bad' : openTasks && openTasks.length > 0 ? 'warn' : 'neutral',
      what: openTasks?.[0]?.title ?? '—',
      whatValue: openTasks ? openTasks.length : null,
      decision: overdue > 0 ? t('tasks.overdue') : t('tasks.add'),
    },
    {
      key: 'communication',
      icon: PhoneCall,
      title: t('leadView.calls'),
      tone: missed ? 'bad' : lastCall ? 'good' : 'neutral',
      what: lastCall ? t(`leadView.callStatus.${lastCall.status}`) : t('leadView.noCalls'),
      whatValue: calls.length || null,
      decision: t('work.buttons.contact'),
    },
  )

  const [picked, setPicked] = useState<Section | null>(null)
  // Open on the thing that needs the rep: a late task, else the next visit, else the first card.
  const fallback: Section = overdue > 0 ? 'tasks' : nextVisit ? 'appointments' : cards[0].key
  const selected = picked && cards.some((c) => c.key === picked) ? picked : fallback

  return (
    <section className="space-y-2" data-testid="lead-work-board">
      <BoardGrid min="13rem" testId="lead-work-cards">
        {cards.map((card) => (
          <BoardCard
            key={card.key}
            testId={`lb-card-${card.key}`}
            title={card.title}
            icon={card.icon}
            tone={card.tone}
            active={selected === card.key}
            onOpen={() => setPicked(card.key)}
            what={card.what}
            whatValue={card.whatValue}
            decision={card.decision}
            attrs={{ 'data-selected': String(selected === card.key) }}
          />
        ))}
      </BoardGrid>

      <div data-testid={`lb-panel-${selected}`}>
        {selected === 'opportunity' && <OpportunityCard leadId={leadId} version={version} />}
        {selected === 'appointments' && <AppointmentsPanel appointments={appointments} />}
        {selected === 'tasks' && <LeadTasks leadId={leadId} />}
        {selected === 'communication' && (
          <div className="space-y-2">
            <CallsPanel calls={calls} />
            {onContact && <button type="button" className="pressable t-small rounded-full bg-[var(--brand)] px-3 py-1 font-semibold text-[var(--brand-ink)]" onClick={onContact} data-testid="lb-contact">
              {t('work.buttons.contact')}
            </button>}
          </div>
        )}
      </div>
    </section>
  )
}
