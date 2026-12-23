import { AlertTriangle, Bot, Check, CheckCheck, Clock, Mail, MessageCircle } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { formatDateTime } from '@/lib/format'
import { cn } from '@/lib/cn'
import type { LeadMessage } from '@/types/api'

/** The whole conversation with one person, both channels in one thread, oldest first; each bubble carries its channel's mark. */
export function ThreadBubbles({ messages }: { messages: LeadMessage[] }) {
  const { t } = useTranslation()

  return (
    <ul className="space-y-2" data-testid="thread-bubbles">
      {messages.map((message) => {
        const outbound = message.direction === 'outbound'
        const Mark = message.channel === 'email' ? Mail : MessageCircle

        return (
          <li key={message.id} className={cn('flex', outbound ? 'justify-start' : 'justify-end')} data-testid={`thread-${message.direction}`}>
            <div className={cn(
              'max-w-[88%] rounded-[var(--radius-panel)] px-3 py-2 text-sm',
              outbound ? 'bg-[var(--brand-soft)]' : 'bg-[var(--color-surface-sunken)]',
              message.status === 'failed' && 'ring-1 ring-[var(--color-status-lost)]',
            )}>
              {message.channel === 'email' && message.subject && <p className="mb-0.5 truncate font-semibold">{message.subject}</p>}
              <p className="whitespace-pre-wrap break-words">{message.body}</p>
              <p className="mt-1 flex items-center gap-1.5 text-[0.75rem] text-[var(--color-ink-subtle)]">
                <Mark className="size-3" aria-label={t(`inbox.channel_${message.channel === 'email' ? 'email' : 'whatsapp'}`)} />
                {message.automated && <Bot className="size-3" aria-label={t('whatsapp.automated')} />}
                <span className="tabular">{formatDateTime(message.created_at)}</span>
                {outbound && <Tick status={message.status} />}
              </p>
              {message.status === 'failed' && message.failure_reason && <p className="mt-0.5 text-[0.75rem] text-[var(--color-status-lost)]">{message.failure_reason}</p>}
            </div>
          </li>
        )
      })}
    </ul>
  )
}

function Tick({ status }: { status: LeadMessage['status'] }) {
  const { t } = useTranslation()
  const icon = {
    pending: <Clock className="size-3" />,
    sent: <Check className="size-3" />,
    delivered: <CheckCheck className="size-3" />,
    read: <CheckCheck className="size-3 text-[var(--color-temp-cold)]" />,
    failed: <AlertTriangle className="size-3 text-[var(--color-status-lost)]" />,
    received: null,
  }[status]

  return <span title={t(`whatsapp.status.${status}`)} data-testid={`thread-status-${status}`}>{icon}</span>
}
