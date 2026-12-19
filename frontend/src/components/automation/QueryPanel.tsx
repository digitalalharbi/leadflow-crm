import { useEffect, useState, type ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { ErrorState, SkeletonCards } from '@/components/ui'
import { useApiError } from '@/hooks/useApiError'

/** How long a panel may show placeholders before it says so and offers a retry. */
export const STALL_MS = 15_000

/** True once `loading` has lasted `ms`; goes back to false the moment loading ends. */
export function useStalled(loading: boolean, ms: number = STALL_MS): boolean {
  const [stalled, setStalled] = useState(false)

  useEffect(() => {
    if (!loading) {
      setStalled(false)

      return
    }

    const timer = setTimeout(() => setStalled(true), ms)

    return () => clearTimeout(timer)
  }, [loading, ms])

  return stalled
}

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
