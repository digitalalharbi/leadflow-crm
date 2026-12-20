import type { ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { ErrorState, SkeletonCards } from '@/components/ui'
import { useApiError } from '@/hooks/useApiError'
import { STALL_MS, useStalled } from '@/hooks/useStalled'

export { STALL_MS, useStalled }

interface QueryLike<T> {
  data: T | undefined
  isLoading: boolean
  isError: boolean
  error: unknown
  refetch: () => unknown
}

/**
 * A panel's three honest states. Loading shows placeholders, but never for ever: a failed request shows its
 * error at once, and a request that has not answered in fifteen seconds is called slow, with a retry.
 */
export function QueryPanel<T>({
  query,
  count = 3,
  testId,
  children,
}: {
  query: QueryLike<T>
  count?: number
  testId?: string
  children: (data: T) => ReactNode
}) {
  const { t } = useTranslation()
  const translateError = useApiError()
  const stalled = useStalled(query.isLoading)

  if (query.data !== undefined) {
    return <>{children(query.data)}</>
  }

  if (query.isError || stalled) {
    return (
      <div data-testid={testId ? `${testId}-error` : 'panel-error'}>
        <ErrorState
          className="py-6"
          message={query.isError ? translateError(query.error) : t('automation.slow')}
          onRetry={() => void query.refetch()}
        />
      </div>
    )
  }

  return <SkeletonCards count={count} />
}
