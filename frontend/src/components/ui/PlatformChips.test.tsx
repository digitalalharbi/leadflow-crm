import { fireEvent, render, screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { PlatformChips } from './PlatformChips'

describe('PlatformChips', () => {
  it('marks each platform with its palette colour and names it by the supplied label', () => {
    render(<PlatformChips label="P" allLabel="All" platforms={['meta', 'tiktok']} names={{ meta: 'Meta Ads' }} value="" onChange={() => undefined} />)
    const meta = screen.getByTestId('platform-chips-meta')
    expect(meta.textContent).toBe('Meta Ads')
    expect(meta.querySelector('span[aria-hidden]')?.getAttribute('style')).toContain('background')
    expect(screen.getByTestId('platform-chips-tiktok').textContent).toBe('tiktok')
  })

  it('choosing a different platform moves the selection, "all" clears it', () => {
    const onChange = vi.fn()
    render(<PlatformChips label="P" allLabel="All" platforms={['meta', 'tiktok']} value="meta" onChange={onChange} />)
    fireEvent.click(screen.getByTestId('platform-chips-tiktok'))
    expect(onChange).toHaveBeenLastCalledWith('tiktok')
    fireEvent.click(screen.getByTestId('platform-chips-all'))
    expect(onChange).toHaveBeenLastCalledWith('')
  })
})
