export const STANDARD_TILL_RESERVE = 1_000_000;
export const isDiscoTill = (id: string, name = '') =>
  [id, name].some(value => /^(?:quầy\s+)?disco[ _-]*[12]$/i.test(value.trim()));
export const isBauStore = (name?: string) => name?.trim().normalize().toLowerCase() === 'bậu';
export const shouldNetDailyShifts = (id: string, name?: string) => isBauStore(name) || isDiscoTill(id, name);
const isCaGoStore = (name = '') => /^(?:quầy\s+)?c[aà]\s*go$/i.test(name.trim().normalize());
export function getTillReserve(id: string, name?: string): number | undefined {
  if (isBauStore(name) || isDiscoTill(id, name)) return STANDARD_TILL_RESERVE;
  if (isCaGoStore(name)) return 500_000;
}

export const tracksTillReserve = (id: string, name?: string) => getTillReserve(id, name) !== undefined;

export type TillEntry = { number: number | null; openingCash: number; actualHandover: number };

export function closingTillEntry(number: number | null, openingCash: number, closingCash: number, transferOut = 0): TillEntry {
  return { number, openingCash, actualHandover: Math.max(0, closingCash - openingCash - transferOut) };
}

export function tillSummary(entries: TillEntry[], reserve: number, total = entries.reduce((sum, entry) => sum + entry.actualHandover, 0)) {
  const notes: string[] = [];
  let retained = 0;
  for (const entry of entries) {
    // Only deduct cash actually available in this shift, even when the deficit carries forward.
    const paid = Math.min(reserve - entry.openingCash, entry.actualHandover);
    if (!(paid > 0)) continue;
    const label = entry.number ? `ca ${Number(entry.number)}` : 'ca chung';
    notes.push(`(Bù két ${label}: ${paid.toLocaleString('vi-VN')}đ)`);
    retained += paid;
  }
  return notes.length ? { amount: total - retained, notes } : undefined;
}

export function tillRowsHtml(summary?: ReturnType<typeof tillSummary>) {
  if (!summary) return '';
  return `<tr class="strong"><td>Tiền bàn giao thực tế</td><td class="right" style="white-space:nowrap">${summary.amount.toLocaleString('vi-VN')} đ</td></tr>` +
    summary.notes.map(note => `<tr><td colspan="2" style="text-align:left;white-space:normal">${note}</td></tr>`).join('');
}
