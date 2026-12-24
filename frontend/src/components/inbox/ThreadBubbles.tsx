import { AlertTriangle, Bot, Check, CheckCheck, Clock, Mail, MessageCircle, RotateCw } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { formatDateTime } from '@/lib/format'
import { cn } from '@/lib/cn'
import { FailureReason } from '@/components/messaging/FailureReason'
import type { LeadMessage } from '@/types/api'

/** The whole conversation with one person, both channels in one thread, oldest first; each bubble carries its channel's mark. */
export function ThreadBubbles({ messages, onRetry, retrying }: { messages: LeadMessage[]; onRetry?: (message: LeadMessage) => void; retrying?: string | null }) {
  return (
    <ul className="space-y-2" data-testid="thread-bubbles">
      {messages.map((message) => (
        <li key={message.id} className={cn('flex', message.direction === 'outbound' ? 'justify-start' : 'justify-end')} data-testid={`thread-${message.direction}`}>
          <ThreadBubble message={message} onRetry={onRetry} retrying={retrying} />
        </li>
      ))}
    </ul>
  )
}

/** One message as a bubble: its channel's mark, its time, how far it got, and — when it failed — why and the way to send it again. */
export function ThreadBubble({ message, onRetry, retrying }: { message: LeadMessage; onRetry?: (message: LeadMessage) => void; retrying?: string | null }) {
  const { t } = useTranslation()
  const outbound = message.direction === 'outbound'
  const Mark = message.channel === 'email' ? Mail : MessageCircle

  return (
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
      {message.status === 'failed' && (
        <div className="mt-1 flex flex-wrap items-center gap-1.5" data-testid="thread-failure">
          {message.failure
            ? <FailureReason group={message.failure.group} kind={message.failure.kind} actor={message.failure.actor} />
            : message.failure_reason && <span className="text-[0.75rem] text-[var(--color-status-lost)]">{message.failure_reason}</span>}
          {onRetry && message.can_retry && (
            <button
              type="button"
              disabled={retrying === message.id}
              onClick={() => onRetry(message)}
              title={t('sendSafety.retry_tip')}
              data-testid="thread-retry"
              className="pressable inline-flex items-center gap-1 rounded-full bg-[var(--color-chrome-fill)] px-2.5 py-1 text-[0.8125rem] font-semibold text-[var(--color-ink)] disabled:opacity-50"
            >
              <RotateCw className={cn('size-3.5', retrying === message.id && 'animate-spin')} aria-hidden />
              {t('sendSafety.retry')}
            </button>
          )}
        </div>
      )}
    </div>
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
