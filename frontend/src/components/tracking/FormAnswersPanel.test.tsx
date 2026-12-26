import { beforeEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, screen } from '@testing-library/react'
import i18n from '@/i18n'
import * as api from '@/lib/api'
import { renderWithProviders } from '@/test/utils'
import { FormAnswersPanel } from './FormAnswersPanel'

describe('FormAnswersPanel', () => {
  beforeEach(async () => { await i18n.changeLanguage('ar'); vi.restoreAllMocks() })

  it('lists each question, opens a choice question to its answers, and never lists free words', async () => {
    vi.spyOn(api, 'apiGet').mockResolvedValue({
      totals: { received: 8, unique: 7, repeats: 1, repeat_rate: 12.5, completeness: 80 },
      platforms: [],
      fields: [
        { key: 'package', label: 'الباقة', type: 'select', answered: 6, blank: 1, answered_rate: 85.7, distinct: 2, free_text: false, best: 'الباقة الذهبية',
          answers: [{ answer: 'الباقة الذهبية', originals: [{ text: 'الباقة الذهبية', n: 2 }, { text: 'الباقه الذهبيه', n: 1 }], n: 3, share: 50, qualified: 3, won: 2, qualified_rate: 100, won_rate: 66.7 }] },
        { key: 'note', label: 'ملاحظة', type: 'text', answered: 14, blank: 0, answered_rate: 100, distinct: 14, free_text: true, best: null, answers: [] },
      ],
    } as never)
    renderWithProviders(<FormAnswersPanel formId="f1" />)

    expect(await screen.findByTestId('answer-field-package')).toBeInTheDocument()
    expect(screen.getByTestId('form-answers-totals')).toHaveTextContent('12.5')
    expect(screen.queryByTestId('answer-groups-package')).toBeNull()
    fireEvent.click(screen.getByTestId('answer-field-package').querySelector('button')!)
    expect(screen.getByTestId('answer-groups-package')).toHaveTextContent('الباقة الذهبية')
    expect(screen.getByTestId('answer-field-note').querySelector('button')).toBeNull()
  })
})
