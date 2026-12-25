import { NextAction, type NextActionData } from '@/components/ui/NextAction'

/** What to do with this customer, in a word, coloured by how soon; the reason is the tooltip. */
export function NextActionChip({ action }: { action: NextActionData | undefined }) {
  return <NextAction action={action} variant="chip" />
}
