import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { FunnelDefinitions } from './FunnelDefinitions'

describe('FunnelDefinitions', () => {
  it('draws the definitions the report carried as one tooltip, and nothing when it carried none', () => {
    const { rerender } = render(<FunnelDefinitions steps={[{ key: 'won', definition: 'حالته «مكسوب»' }, { key: 'leads' }]} />)
    expect(screen.getByTestId('funnel-definitions')).toHaveAttribute('aria-label', expect.stringContaining('حالته «مكسوب»'))
    rerender(<FunnelDefinitions steps={[{ key: 'leads' }]} />)
    expect(screen.queryByTestId('funnel-definitions')).toBeNull()
  })
})
