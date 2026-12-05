const existingShiftStores = new Set(['cafe', 'restaurant', 'bakery']);

/** Remove display grouping before storing an edited opening amount. */
export function normalizeOpeningCashInput(input: string): string {
  return input.replace(/[., ]/g, '');
}

export function parseOpeningCash(input: string, takeaway: boolean): number | null {
  const value = input.trim();
  if (!/^(?:\d+|\d{1,3}(?:[., ]\d{3})+)$/.test(value)) return null;
  const amount = Number(value.replace(/[., ]/g, ''));
  return Number.isFinite(amount) && amount <= 999999999999.99 && (takeaway ? amount >= 0 : amount > 0) ? amount : null;
}

/** Existing shift rules stay unchanged; newly created takeaway counters also use shifts. */
export function supportsCashierShifts(storeId: string, store?: { isTakeAway: boolean }): boolean {
  return existingShiftStores.has(storeId) || store?.isTakeAway === true;
}
