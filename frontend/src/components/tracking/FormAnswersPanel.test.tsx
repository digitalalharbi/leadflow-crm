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
      range: { from: '2026-12-01', to: '2026-12-30' },
      totals: { received: 8, unique: 7, repeats: 1, repeat_rate: 12.5, completeness: 80 },
      platforms: [],
      fields: [
        { key: 'package', label: 'الباقة', type: 'select', answered: 6, blank: 1, answered_rate: 85.7, distinct: 2, free_text: false, best: 'الباقة الذهبية',
          bands: [], answers: [{ ref: 'الباقه الذهبيه', answer: 'الباقة الذهبية', originals: [{ text: 'الباقة الذهبية', n: 2 }, { text: 'الباقه الذهبيه', n: 1 }], n: 3, share: 50, qualified: 3, won: 2, qualified_rate: 100, won_rate: 66.7 }] },
        { key: 'note', label: 'ملاحظة', type: 'text', answered: 14, blank: 0, answered_rate: 100, distinct: 14, free_text: true, best: null, answers: [], bands: [] },
        { key: 'budget', label: 'الميزانية', type: 'number', answered: 8, blank: 1, answered_rate: 88.9, distinct: 8, free_text: true, best: null, answers: [], bands: [{ ref: '100000..200000', from: 100000, to: 200000, n: 2, qualified: 1, won: 0, qualified_rate: 50, won_rate: 0 }] },
      ],
    } as never)
    renderWithProviders(<FormAnswersPanel formId="f1" />)

    expect(await screen.findByTestId('answer-field-package')).toBeInTheDocument()
    expect(screen.getByTestId('form-answers-totals')).toHaveTextContent('12.5')
    expect(screen.queryByTestId('answer-groups-package')).toBeNull()
    fireEvent.click(screen.getByTestId('answer-field-package').querySelector('button')!)
    expect(screen.getByTestId('answer-groups-package')).toHaveTextContent('الباقة الذهبية')
    expect(screen.getByTestId('answer-field-note').querySelector('button')).toBeNull()
    // Every number opens the people it counts, by the same range of dates.
    expect(screen.getByTestId('answer-open-package-الباقه الذهبيه')).toHaveAttribute('href', expect.stringContaining('answer_form=f1&answer_field=package'))
    expect(screen.getByTestId('answer-open-package-الباقه الذهبيه').getAttribute('href')).toContain('date_from=2026-12-01')
    // A number question opens to bands, never to a column of different numbers.
    fireEvent.click(screen.getByTestId('answer-field-budget').querySelector('button')!)
    expect(screen.getByTestId('answer-band-budget-100000..200000').getAttribute('href')).toContain('answer=100000..200000')
  })
})
