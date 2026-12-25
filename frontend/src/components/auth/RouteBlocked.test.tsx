import { describe, expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import { renderWithProviders } from '@/test/utils'
import { RouteBlocked } from './RouteBlocked'

describe('RouteBlocked', () => {
  it('says the screen is outside the role and offers the way to the first screen the role has', () => {
    renderWithProviders(<RouteBlocked from="/tasks" to="/leads" />)

    const note = screen.getByTestId('route-blocked')
    expect(note).toHaveAttribute('data-from', '/tasks')
    expect(note).toHaveTextContent('هالصفحة خارج صلاحيتك')
    expect(screen.getByTestId('route-blocked-go')).toHaveAttribute('href', '/leads')
  })
})
