import type { ReactNode } from 'react'

/**
 * The thin item a compact row sits in inside a list: it carries the row's test id and status for the screens and specs
 * that find a visit or a hold by them, and keeps the sheets and forms of that row next to it.
 */
export function RowShell({ testId, status, tone, row, children }: { testId: string; status: string; tone: string; row: ReactNode; children?: ReactNode }) {
  return <li data-testid={testId} data-status={status} data-tone={tone} className="min-w-0"><ul className="min-w-0">{row}</ul>{children}</li>
}
