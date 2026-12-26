import { AlertCircle, RefreshCw } from 'lucide-react'
import { useTranslation } from 'react-i18next'
import { StatusStrip } from '@/components/ui'

/**
 * A read that failed, in one row: what happened, and the way to try again. The full-page error state is a dead end of
 * about 220px on a phone; inside a tab that already shows other things, one line says the same and keeps the rest in view.
 */
export function LoadFailedStrip({ onRetry, message, testId = 'load-failed' }: { onRetry: () => void; message?: string; testId?: string }) {
  const { t } = useTranslation()

  return (
    <StatusStrip
      testId={testId}
      tone="bad"
      icon={AlertCircle}
      label={message ?? t('errors.title')}
      action={
        <button type="button" onClick={onRetry} aria-label={t('common.retry')} title={t('common.retry')} data-testid={`${testId}-retry`} className="pressable grid size-8 shrink-0 place-items-center rounded-full hover:bg-[var(--color-surface)]">
          <RefreshCw className="size-4" aria-hidden />
        </button>
      }
    />
  )
}
