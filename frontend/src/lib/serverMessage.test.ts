import { describe, expect, it } from 'vitest'
import i18n from '@/i18n'
import { serverMessageKey, translateServerMessage } from './serverMessage'

const t = (key: string, options?: Record<string, unknown>) => i18n.t(key, options) as string

describe('server messages on the sign-in journey', () => {
  it('turns the English sign-in refusal into the reader’s language', async () => {
    await i18n.changeLanguage('ar')
    expect(translateServerMessage('These credentials do not match our records.', t)).toBe('البريد أو كلمة المرور غير صحيحة.')
    expect(translateServerMessage('This link has expired or was already used.', t)).toBe('الرابط منتهي أو مستخدم من قبل.')
  })

  it('reads Laravel’s validation sentences by shape, keeping the number', async () => {
    await i18n.changeLanguage('ar')
    expect(serverMessageKey('The password field must be at least 8 characters.')).toEqual({ key: 'server.min', params: { min: '8' } })
    expect(translateServerMessage('The password field must be at least 8 characters.', t)).toBe('8 أحرف على الأقل.')
    expect(translateServerMessage('The email field is required.', t)).toBe('هذا الحقل مطلوب.')
    expect(translateServerMessage('The password field confirmation does not match.', t)).toBe('كلمتا المرور غير متطابقتين.')
  })

  it('leaves anything it does not know exactly as the server sent it', async () => {
    await i18n.changeLanguage('ar')
    expect(serverMessageKey('Something nobody listed.')).toBeNull()
    expect(translateServerMessage('Something nobody listed.', t)).toBe('Something nobody listed.')
  })
})
