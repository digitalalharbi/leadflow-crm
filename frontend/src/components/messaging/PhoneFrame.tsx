import type { ReactNode } from 'react'
import { CheckCheck } from 'lucide-react'
import { cn } from '@/lib/cn'

/**
 * A WhatsApp message as the customer will see it: a phone's chat, the bubble, the time.
 * Pure presentation — the text comes from the server's own renderer (or the library's sample).
 */
export function PhoneFrame({ title, text, className, testId }: { title: string; text: ReactNode; className?: string; testId?: string }) {
  return (
    <div className={cn('mx-auto w-full max-w-[17rem] overflow-hidden rounded-[1.5rem] border-[5px] border-[var(--color-ink)] bg-[#e7ddd3]', className)} data-testid={testId}>
      <div className="flex items-center gap-2 bg-[#075e54] px-3 py-2 text-white">
        <span className="grid size-6 shrink-0 place-items-center rounded-full bg-white/25 text-[0.6875rem] font-bold" aria-hidden>{title.slice(0, 1)}</span>
        <span className="min-w-0 truncate text-[0.8125rem] font-semibold" title={title}>{title}</span>
      </div>
      <div className="min-h-[7rem] p-3">
        <div className="ms-auto w-fit max-w-[92%] rounded-xl rounded-te-sm bg-[#d9fdd3] px-3 py-2 text-[0.8125rem] leading-relaxed text-[#111b21] shadow-sm">
          <p className="whitespace-pre-wrap break-words" dir="auto">{text || '…'}</p>
          <span className="mt-1 flex items-center justify-end gap-0.5 text-[0.625rem] text-[#667781]" dir="ltr">
            10:30 <CheckCheck className="size-3 text-[#53bdeb]" aria-hidden />
          </span>
        </div>
      </div>
    </div>
  )
}
