import { apiRequest } from '@/lib/api';
import { tracksTillReserve } from '../features/stores/tillReserve';

export function usesShiftSlipPrinter(store?: { id: string; name: string; isTakeAway?: boolean; takeawayPrintingEnabled?: boolean }) {
  return Boolean(store?.isTakeAway && store.takeawayPrintingEnabled &&
    tracksTillReserve(store.id, store.name));
}

export async function printShiftSlip(storeId: string, shiftId: string, html: string, queued: boolean, browserPrint: (html: string) => void, reprint = false) {
  if (!queued) {
    browserPrint(html);
    return;
  }
  const doc = new DOMParser().parseFromString(html, 'text/html');
  doc.querySelectorAll('br').forEach(br => br.replaceWith('\n'));
  const lines = Array.from(doc.body.querySelectorAll('h1,h2,h3,p,tr,footer'), element => ({
    text: (element.querySelector('td') ?? element).textContent?.trim() ?? '',
    value: element.querySelector('td:nth-child(2)')?.textContent?.trim() ?? '',
    bold: element.matches('h1,h2,h3,.section-title,.total,.strong'),
  }));
  await apiRequest('/takeaway-print-jobs.php', {
    method: 'POST',
    body: JSON.stringify({ action: 'shift-slip', storeId, shiftId, lines, requestId: reprint ? crypto.randomUUID() : null }),
  });
}
