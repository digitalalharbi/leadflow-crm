import { describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { FormAnswers } from './FormAnswers'

describe('FormAnswers', () => {
  it('shows each answered question as a row and nothing when nothing was answered', () => {
    const { rerender, container } = render(<FormAnswers lead={{ custom_fields: [{ key: 'service_type', label: 'الخدمة', type: 'select', value: 'تقويم' }, { key: 'note', label: 'ملاحظة', type: 'text', value: '' }] }} />)
    expect(screen.getByTestId('form-answer-service_type')).toHaveTextContent('تقويم')
    expect(screen.queryByTestId('form-answer-note')).toBeNull()

    rerender(<FormAnswers lead={{ custom_fields: [] }} />)
    expect(container).toBeEmptyDOMElement()
  })
})
