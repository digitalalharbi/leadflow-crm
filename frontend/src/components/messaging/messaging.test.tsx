import { beforeAll, describe, expect, it } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import i18n from '@/i18n'
import { sampleFill } from '@/features/messaging'
import { DeliveryChips } from './DeliveryChips'
import { FailureReason } from './FailureReason'
import { ChoiceChips } from './ChoiceChips'
import { PhoneFrame } from './PhoneFrame'

beforeAll(async () => {
  await i18n.changeLanguage('ar')
})

describe('delivery chips', () => {
  it('shows a dash for a signal the provider never gives, and a real zero as a number', () => {
    render(<DeliveryChips counts={{ sent: 5, delivered: null, read: 0, replied: null, failed: 1 }} />)

    expect(screen.getByTestId('chip-delivered')).toHaveTextContent('—')
    expect(screen.getByTestId('chip-replied')).toHaveTextContent('—')
    expect(screen.getByTestId('chip-read')).toHaveTextContent('0')
    expect(screen.getByTestId('chip-sent')).toHaveTextContent('5')
  })
})

describe('failure reason', () => {
  it('names the reason and whose move it is, and an owner action has no link for the workspace', () => {
    render(
      <MemoryRouter>
        <FailureReason group="mail_credentials" kind="setup" actor="owner" count={438} />
        <FailureReason group="whatsapp_not_connected" kind="setup" actor="admin" count={59} />
      </MemoryRouter>,
    )

    const owner = screen.getByTestId('reason-mail_credentials')
    expect(owner.tagName).toBe('SPAN')
    expect(owner).toHaveAttribute('title', expect.stringContaining('مالك المنصة'))
    const admin = screen.getByTestId('reason-whatsapp_not_connected')
    expect(admin).toHaveAttribute('href', '/integrations')
  })
})

describe('library preview', () => {
  it('fills a missing value with the writer\'s fallback and never leaves braces', () => {
    expect(sampleFill('هلا {{name|بك}}')).toBe('هلا خالد')
    expect(sampleFill('هلا {{unknown_thing|بك}} {{1}} {{oops')).not.toMatch(/\{\{|\}\}/)
    expect(sampleFill('هلا {{unknown_thing|بك}}')).toBe('هلا بك')
  })
})

describe('chips and phone', () => {
  it('chooses with chips, not a dropdown', () => {
    const picked: string[] = []
    render(<ChoiceChips label="x" value="a" onChange={(v) => picked.push(v)} options={[{ key: 'a', label: 'A' }, { key: 'b', label: 'B' }]} />)

    screen.getByRole('radio', { name: 'B' }).click()
    expect(picked).toEqual(['b'])
    expect(document.querySelector('select')).toBeNull()
  })

  it('clips a long company name rather than stretching the frame', () => {
    render(<PhoneFrame title={'اسم شركة طويل جدًا '.repeat(10)} text="مرحبا" testId="p" />)

    expect(screen.getByTestId('p').querySelector('.truncate')).not.toBeNull()
  })
})
