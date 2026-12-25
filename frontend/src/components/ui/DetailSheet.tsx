import type { ReactNode } from 'react'
import { Drawer } from './Drawer'

/**
 * The detail of a row, one press away: the list behind it stays where it was. A thin name for `Drawer` so pages say what
 * they mean (a row's detail) and the compact system has one place to change how details open.
 */
export function DetailSheet({ open, onClose, title, subtitle, actions, children, testId, size = 'md' }: {
  open: boolean
  onClose: () => void
  title: ReactNode
  subtitle?: ReactNode
  /** The row's own actions, at the foot, where the thumb is. */
  actions?: ReactNode
  children: ReactNode
  testId?: string
  size?: 'sm' | 'md' | 'lg' | 'xl'
}) {
  return <Drawer open={open} onClose={onClose} title={title} description={subtitle} footer={actions} size={size} testId={testId}>{children}</Drawer>
}
