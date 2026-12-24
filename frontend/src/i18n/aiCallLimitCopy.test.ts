import { describe, expect, it } from 'vitest'
import ar from './ar'
import en from './en'

type Tree = { [key: string]: Tree | string }

function walk(tree: Tree, path: string[] = []): Array<[string, string]> {
  return Object.entries(tree).flatMap(([key, value]) => (typeof value === 'string' ? [[[...path, key].join('.'), value] as [string, string]] : walk(value, [...path, key])))
}

/**
 * The AI service is limited by a number of CALLS per plan and per month, never by money. No string about that limit may call
 * it a spend, cost, budget or financial limit, in either language, and a legacy provider key name must never reach the screen.
 */
describe('the AI call limit is never described as a spend limit', () => {
  const aiLimitKeys = /(^|\.)(ai_monthly_call_cap|ai_plan_quotas|ai_no_plan_quota|plan_no_quota|plan_quota_reached|platform_cap_reached|aiUsage|aiHint)$/
  const money = /(spend|spending|cost|budget|financ|dollar|usd|\$|إنفاق|صرف|تكلفة|ميزانية|مالي|دولار|ريال|ر\.س)/i

  for (const [name, locale] of [['ar', ar], ['en', en]] as const) {
    it(`${name}: the call-limit strings talk about calls, not money`, () => {
      const hits = walk(locale as unknown as Tree).filter(([key]) => aiLimitKeys.test(key))
      expect(hits.length).toBeGreaterThanOrEqual(6)
      for (const [key, text] of hits) expect(text, key).not.toMatch(money)
    })

    it(`${name}: no string names the provider key variable`, () => {
      for (const [key, text] of walk(locale as unknown as Tree)) expect(text, key).not.toMatch(/ANTHROPIC_API_KEY|sk-ant-/)
    })
  }
})
