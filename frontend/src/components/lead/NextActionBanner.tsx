import type { NextAction as NextActionData } from '@/types/api'
import { NextAction } from '@/components/ui/NextAction'

/** The customer page's banner: the shared next-action component, as a button that does the suggested step. */
export function NextActionBanner({ action, onAct }: { action: NextActionData | undefined; onAct: (action: string) => void }) {
  return <NextAction action={action} variant="banner" onAct={onAct} />
}
