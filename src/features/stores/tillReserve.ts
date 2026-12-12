import { isDiscoOne } from './discoGiftPromotion';

export const STANDARD_TILL_RESERVE = 1_000_000;
export const isBauStore = (name?: string) => name?.trim().normalize().toLowerCase() === 'bậu';
export const tracksTillReserve = (id: string, name?: string) => isBauStore(name) || isDiscoOne(id, name);

export type TillEntry = { number: number | null; openingCash: number; actualHandover: number };

export function closingTillEntry(number: number | null, openingCash: number, closingCash: number, transferOut = 0): TillEntry {
  return { number, openingCash, actualHandover: Math.max(0, closingCash - openingCash - transferOut) };
}

export function tillSummary(entries: TillEntry[], total = entries.reduce((sum, entry) => sum + entry.actualHandover, 0)) {
  const details: { label: string; amount: number }[] = [];
  let retained = 0;
  for (const entry of entries) {
    const missing = STANDARD_TILL_RESERVE - entry.openingCash;
    if (!(missing > 0)) continue;
    const label = entry.number ? `ca ${Number(entry.number)}` : 'ca chung';
    details.push({ label: `Thiếu két đầu ${label}`, amount: missing });
    // A shift can only replenish the reserve from its own available cash.
    const paid = Math.min(missing, entry.actualHandover);
    if (paid > 0) {
      details.push({ label: `Bù két ${label}`, amount: paid });
      retained += paid;
    }
  }
  return { details, amount: retained > 0 ? total - retained : null };
}

export function tillRowsHtml(summary?: ReturnType<typeof tillSummary>) {
  if (!summary) return '';
  const row = (label: string, amount: number, strong = false) =>
    `<tr class="${strong ? 'strong' : ''}"><td>${label}</td><td class="right" style="white-space:nowrap">${amount.toLocaleString('vi-VN')} đ</td></tr>`;
  return summary.details.map(item => row(item.label, item.amount)).join('') +
    (summary.amount === null ? '' : row('Tiền bàn giao thực tế', summary.amount, true));
}
