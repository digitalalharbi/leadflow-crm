import { AlertTriangle, Check, CheckCheck, Clock, HelpCircle, Inbox } from 'lucide-react'
import type { LucideIcon } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { StatusMark } from '@/components/ui'
import type { Tone } from '@/components/visual/tones'
import type { SendState } from '@/features/sendState'

const LOOK: Record<SendState, { tone: Tone; Icon: LucideIcon }> = {
  queued: { tone: 'neutral', Icon: Clock },
  accepted: { tone: 'brand', Icon: Inbox },
  delivered: { tone: 'good', Icon: Check },
  read: { tone: 'good', Icon: CheckCheck },
  failed: { tone: 'bad', Icon: AlertTriangle },
  unknown: { tone: 'warn', Icon: HelpCircle },
}

/** One outbound message's real state as a small mark; the word and what it does not prove are the tooltip. */
export function SendStateChip({ state }: { state: SendState }) {
  const { t } = useTranslation()
  const { tone, Icon } = LOOK[state]

  return <StatusMark tone={tone} icon={Icon} label={`${t(`sendState.${state}`)} — ${t(`sendState.tip.${state}`)}`} testId={`send-state-${state}`} />
}
