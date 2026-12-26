import { describe, expect, it } from 'vitest'
import i18n from '@/i18n'
import { applyStageLabels } from './stageLabels'

describe('a workspace naming its stages', () => {
  it('renames the stage everywhere and gives the product word back when cleared or switched', async () => {
    await i18n.changeLanguage('ar')
    const usual = i18n.t('status.qualified')

    applyStageLabels({ qualified: 'مؤهل مبدئيًا' })
    expect(i18n.t('status.qualified')).toBe('مؤهل مبدئيًا')
    expect(i18n.t('status.won')).not.toBe('')

    applyStageLabels({ won: 'حُجز' })
    expect(i18n.t('status.qualified')).toBe(usual)
    expect(i18n.t('status.won')).toBe('حُجز')

    applyStageLabels(undefined)
    expect(i18n.t('status.qualified')).toBe(usual)
    expect(i18n.t('status.won')).not.toBe('حُجز')
  })
})
