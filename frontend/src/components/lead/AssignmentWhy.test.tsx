import { describe, expect, it, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
import { AssignmentWhy } from './AssignmentWhy'
import { renderWithProviders } from '@/test/utils'
import i18n from '@/i18n'

const act = (meta: Record<string, unknown> | null) => ({ id: 'x', type: 'assigned', description: null, meta, user: null, created_at: '2026-12-01T10:00:00Z' })

describe('AssignmentWhy', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar') })

  it('says in one sentence who got the lead and why', () => {
    renderWithProviders(<AssignmentWhy owner="سارة" activities={[act({ why: { rules: ['project', 'language'], strategy: 'workload', availability: true } })]} />)
    const text = screen.getByTestId('assignment-why').textContent ?? ''
    expect(text).toContain('سارة')
    expect(text).toContain('الأقل ضغطًا')
  })

  it('is absent for a lead given by hand', () => {
    renderWithProviders(<AssignmentWhy owner="سارة" activities={[act({ assigned_to: 1 })]} />)
    expect(screen.queryByTestId('assignment-why')).toBeNull()
  })
})
