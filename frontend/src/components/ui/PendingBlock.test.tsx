import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, fireEvent, render, screen } from '@testing-library/react'
import i18n from '@/i18n'
import { PendingBlock } from './States'
import { STALL_MS } from '@/hooks/useStalled'

describe('PendingBlock', () => {
  beforeEach(async () => {
    vi.useFakeTimers()
    await i18n.changeLanguage('en')
  })
  afterEach(() => vi.useRealTimers())

  it('is a skeleton while the read is pending', () => {
    const { container } = render(<PendingBlock className="h-10" />)
    expect(container.querySelector('.skeleton')).toBeTruthy()
    expect(screen.queryByRole('button')).toBeNull()
  })

  it('becomes an error with a retry the moment the read fails', () => {
    const retry = vi.fn()
    const { container } = render(<PendingBlock className="h-10" failed onRetry={retry} />)
    expect(container.querySelector('.skeleton')).toBeNull()
    fireEvent.click(screen.getByRole('button'))
    expect(retry).toHaveBeenCalledTimes(1)
  })

  it('is never a skeleton for ever: a read that does not answer is called slow, with a retry', () => {
    const { container } = render(<PendingBlock className="h-10" onRetry={() => undefined} />)
    act(() => {
      vi.advanceTimersByTime(STALL_MS + 100)
    })
    expect(container.querySelector('.skeleton')).toBeNull()
    expect(screen.getByRole('button')).toBeTruthy()
  })
})
