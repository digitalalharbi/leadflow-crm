import type { Locator, Page } from '@playwright/test'

/**
 * Picks an option of a ChoiceSelect, whichever form it took: a few short options are chips
 * (`<testid>-<key>`), a longer set is the searchable picker (`<testid>-trigger`, then
 * `<testid>-option-<key>`). Choose by `key` or by the visible `label`.
 */
export async function choose(scope: Page | Locator, testId: string, pick: { key?: string; label?: string }): Promise<void> {
  const trigger = scope.getByTestId(`${testId}-trigger`)
  if (await trigger.count()) {
    await trigger.click()
    const option = pick.key !== undefined
      ? scope.getByTestId(`${testId}-option-${pick.key}`)
      : scope.getByTestId(testId).getByRole('option', { name: pick.label, exact: true })
    await option.click()
    return
  }
  const chip = pick.key !== undefined
    ? scope.getByTestId(`${testId}-${pick.key}`)
    : scope.getByTestId(testId).getByRole('radio', { name: pick.label, exact: true })
  await chip.click()
}

/** Picks the first real option (not the "all" / empty one) of a ChoiceSelect, whichever form it took. */
export async function chooseFirst(scope: Page | Locator, testId: string): Promise<void> {
  const trigger = scope.getByTestId(`${testId}-trigger`)
  if (await trigger.count()) {
    await trigger.click()
    await scope.getByTestId(testId).getByRole('option').nth(1).click()
    return
  }
  await scope.getByTestId(testId).getByRole('radio').nth(1).click()
}
