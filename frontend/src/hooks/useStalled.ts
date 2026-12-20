import { useEffect, useState } from 'react'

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
