import type { Locator, Page } from '@playwright/test'

/**
 * Picks an option of a ChoiceSelect, whichever form it took: a few short options are chips (`<testid>-<key>`), a
 * longer set is the open picker (`<testid>-option-<key>`, with a filter box above a long one). Both are radios you
 * tap; nothing opens. Choose by `key` or by the visible `label`.
 */
export async function choose(scope: Page | Locator, testId: string, pick: { key?: string; label?: string }): Promise<void> {
  await settle(scope, testId)
  const option = pick.key !== undefined
    ? scope.locator(`[data-testid="${testId}-option-${pick.key}"], [data-testid="${testId}-${pick.key}"]`).first()
    : scope.getByTestId(testId).getByRole('radio', { name: pick.label, exact: true }).first()
  await option.click()
}

/** Picks the first real option (not the "all" / empty one) of a ChoiceSelect, whichever form it took. */
export async function chooseFirst(scope: Page | Locator, testId: string): Promise<void> {
  await settle(scope, testId)
  await scope.getByTestId(testId).getByRole('radio').nth(1).click()
}

/** Waits until the choice has options to show: a drawer can open before the list that fills it has arrived. */
async function settle(scope: Page | Locator, testId: string): Promise<void> {
  await scope.locator(`[data-testid^="${testId}-"]`).first().waitFor({ state: 'visible' })
}
