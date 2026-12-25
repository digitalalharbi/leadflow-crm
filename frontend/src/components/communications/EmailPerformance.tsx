import { ChannelFunnelBoard } from '@/components/communications/ChannelFunnelBoard'
import { MailboxStatus } from '@/components/communications/MailboxStatus'

/** Email's performance in one place: which mailbox it leaves from and reads replies on, and how far what it sent got. */
export function EmailPerformance({ days }: { days?: number }) {
  return (
    <div className="min-w-0 space-y-3" data-testid="email-performance">
      <MailboxStatus />
      <ChannelFunnelBoard channel="email" period={days} />
    </div>
  )
}
