export const STANDARD_TILL_RESERVE = 1_000_000;

export function nextOpeningLabel(businessDate: string) {
  const next = new Date(`${businessDate}T00:00:00Z`);
  if (Number.isNaN(next.getTime())) return 'Tiền mở ca 1';
  next.setUTCDate(next.getUTCDate() + 1);
  return `Tiền mở ca 1 (${next.toISOString().slice(0, 10).split('-').reverse().join('/')})`;
}

export function dailyReserveBalance(id: string, name: string | undefined, shifts: {
  openedAt?: { seconds: number } | null; openingCash?: number | null;
}[], netCash: number) {
  const reserve = getTillReserve(id, name);
  if (!shifts.length || reserve === undefined) return;
  const first = shifts.reduce((a, b) => (a.openedAt?.seconds ?? Infinity) <= (b.openedAt?.seconds ?? Infinity) ? a : b);
  const opening = Number(first.openingCash ?? 0);
  const balance = opening + netCash;
  return { opening, handover: balance - reserve, carry: Math.min(balance, reserve) };
}
export const isDiscoTill = (id: string, name = '') =>
  [id, name].some(value => /^(?:quầy\s+)?disco[ _-]*[12]$/i.test(value.trim()));
export const isBauStore = (name?: string) => name?.trim().normalize().toLowerCase() === 'bậu';
const isCaGoStore = (name = '') => /^(?:quầy\s+)?c[aà]\s*go$/i.test(name.trim().normalize());
export function getTillReserve(id: string, name?: string): number | undefined {
  if (isBauStore(name) || isDiscoTill(id, name)) return STANDARD_TILL_RESERVE;
  if (isCaGoStore(name)) return 500_000;
  if (/^(?:quầy\s+)?la\s*c[aà]$/i.test(name?.trim().normalize() ?? '')) return 300_000;
}

export const tracksTillReserve = (id: string, name?: string) => getTillReserve(id, name) !== undefined;
export const shouldNetDailyShifts = tracksTillReserve;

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
