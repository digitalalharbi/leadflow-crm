import { describe, expect, it } from 'vitest'
import { renderHook } from '@testing-library/react'
import { useReportCtx } from './ReportSections'
import type { SharedReportData } from '@/features/reportShares'

describe('the report context never turns an absent figure into a zero', () => {
  it('shows a dash for null and undefined, and a real zero as 0', () => {
    const { result } = renderHook(() => useReportCtx({ report: { currency: 'SAR' } } as unknown as SharedReportData))
    expect(result.current.num(null)).toBe('—')
    expect(result.current.num(undefined)).toBe('—')
    expect(result.current.num(0)).toMatch(/^[0٠]$/)
    expect(result.current.money(null)).toBe('—')
  })
})
