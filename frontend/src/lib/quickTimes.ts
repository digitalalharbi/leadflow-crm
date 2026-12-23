/**
 * The few moments a rep actually reschedules to, as one-tap choices instead of a date picker:
 * in a few hours, tomorrow morning, in three days, next week. Computed on the device, in its own
 * clock, and always in the future.
 */
export type QuickTimeKey = 'hours3' | 'tomorrow' | 'days3' | 'week'

export const QUICK_TIME_KEYS: QuickTimeKey[] = ['hours3', 'tomorrow', 'days3', 'week']

/** Nine in the morning: the hour a follow-up is most likely to be answered. */
const MORNING = 9

export function quickTime(key: QuickTimeKey, from: Date = new Date()): Date {
  if (key === 'hours3') return new Date(from.getTime() + 3 * 3_600_000)

  const days = key === 'tomorrow' ? 1 : key === 'days3' ? 3 : 7
  const day = new Date(from)
  day.setDate(day.getDate() + days)
  day.setHours(MORNING, 0, 0, 0)

  return day
}

/** A value for an `<input type="datetime-local">`, in the device's own time. */
export function toLocalInput(date: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0')

  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}
