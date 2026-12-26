import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import i18n from '@/i18n'
import { ChangeChips } from './JourneyTimeline'

describe('the change log in the journey', () => {
  it('shows each changed field with its old and new value', async () => {
    await i18n.changeLanguage('ar')
    render(<ChangeChips changes={{ city: { from: 'الرياض', to: 'جدة' } }} />)

    expect(screen.getByTestId('journey-changes')).toHaveTextContent('المدينة')
    expect(screen.getByTestId('journey-changes')).toHaveTextContent('الرياض')
    expect(screen.getByTestId('journey-changes')).toHaveTextContent('جدة')
  })
})

describe('an edit that only names its fields', () => {
  it('shows the name alone when the server gave no values', async () => {
    await i18n.changeLanguage('ar')
    render(<ChangeChips changes={{ project_id: { from: null, to: null } }} />)

    expect(screen.getByTestId('journey-changes')).toHaveTextContent('المشروع')
    expect(screen.getByTestId('journey-changes')).not.toHaveTextContent('←')
  })
})
