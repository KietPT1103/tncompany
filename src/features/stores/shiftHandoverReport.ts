import { dailyProductReportHtml, type DailyProductReport } from './dailyProductReport';
import { tillRowsHtml, type tillSummary } from './tillReserve';
type Summary = { cashSales: number; transferSales: number; totalSales: number; incomeVouchers: number; expenseVouchers: number };
export type EndOfDayHandover = Summary & {
  shifts: Record<'shift_1' | 'shift_2' | 'shift_3', number>;
  total: number; expectedTotal: number; difference: number;
};
const PRINT_FONT_FAMILY = "'Tahoma', 'Segoe UI', Arial, sans-serif";
const PRINT_TAIL_SPACE_MM = 8;
const formatCurrency = (value: number) => Number(value || 0).toLocaleString('vi-VN');
const escapeHtml = (value: string) => value.replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]!));
export function shiftHandoverReportHtml({storeId, shiftLabel, activeShift, openedAtText, closedAtText,
  closeShiftSummary, closeShiftDrinkItems, closeShiftBakeryItems, reconciledClosingCash, handoverAmount,
  diffInfo, endOfDayHandover, endOfDayTransferNotes, finalClosingNote, dailyProducts, shiftTill, dayTill}: {
  shiftTill?: ReturnType<typeof tillSummary>;
  dayTill?: ReturnType<typeof tillSummary>;
  dailyProducts?: DailyProductReport | null;
  storeId: string; shiftLabel: string; activeShift: {cashierName: string; openingCash: number};
  openedAtText: string; closedAtText: string; closeShiftSummary: Summary;
  closeShiftDrinkItems: number; closeShiftBakeryItems: number; reconciledClosingCash: number;
  handoverAmount: number; diffInfo: {label: string; amount: number};
  endOfDayHandover: EndOfDayHandover | null; endOfDayTransferNotes: string[]; finalClosingNote: string;
}): string {
      const endOfDaySection = endOfDayHandover
        ? `<div class="section">
            <p class="section-title">Kết ngày - Tổng hợp cả ngày</p>
            <table>
              <tr><td>Tổng doanh thu</td><td class="right">${formatCurrency(endOfDayHandover.totalSales)} đ</td></tr>
              <tr><td>Tiền mặt</td><td class="right">${formatCurrency(endOfDayHandover.cashSales)} đ</td></tr>
              <tr><td>Chuyển khoản</td><td class="right">${formatCurrency(endOfDayHandover.transferSales)} đ</td></tr>
              <tr><td>Phiếu thu</td><td class="right">+${formatCurrency(endOfDayHandover.incomeVouchers)} đ</td></tr>
              <tr><td>Phiếu chi</td><td class="right">-${formatCurrency(endOfDayHandover.expenseVouchers)} đ</td></tr>
              <tr class="total"><td>Tiền phải bàn giao</td><td class="right">${formatCurrency(endOfDayHandover.expectedTotal)} đ</td></tr>
            </table>
          </div>
          <div class="section">
            <p class="section-title">Tiền thực tế bàn giao 3 ca</p>
            <table>
              <tr><td>Ca 1</td><td class="right">${formatCurrency(endOfDayHandover.shifts.shift_1)} đ</td></tr>
              <tr><td>Ca 2</td><td class="right">${formatCurrency(endOfDayHandover.shifts.shift_2)} đ</td></tr>
              <tr><td>Ca 3</td><td class="right">${formatCurrency(endOfDayHandover.shifts.shift_3)} đ</td></tr>
              <tr class="total"><td>${dayTill?.amount != null ? 'Tổng trước bù két' : 'Tổng thực tế cả ngày'}</td><td class="right">${formatCurrency(endOfDayHandover.total)} đ</td></tr>
              ${tillRowsHtml(dayTill)}
            </table>
            ${endOfDayTransferNotes.map(note => `<p style="font-size:10px">${escapeHtml(note)}</p>`).join("")}
          </div>`
        : "";

      return `
        <html lang="vi">
          <head>
            <meta charset="UTF-8" />
            <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
            <title>Phiếu bàn giao ca</title>
            <style>
              @page { size: 80mm auto; margin: 4mm; }
              body { font-family: ${PRINT_FONT_FAMILY}; width: 80mm; margin: 0 auto; padding: 4mm; font-size: 12px; }
              h2, h3, p { margin: 0; }
              h2 { text-align: center; font-size: 18px; }
              .subtitle { margin-top: 2px; text-align: center; }
              .section { margin-top: 8px; border-top: 1px dashed #777; padding-top: 6px; }
              .section-title { margin-bottom: 3px; font-size: 11px; font-weight: 700; text-transform: uppercase; }
              table { width: 100%; border-collapse: collapse; }
              td { padding: 3px 0; vertical-align: top; }
              .right { text-align: right; }
              .total td { border-top: 1px solid #555; padding-top: 5px; font-weight: 700; }
              .strong td { font-weight: 700; }
              .line { border-top: 1px dashed #999; margin: 8px 0; }
              .tail-space { height: ${PRINT_TAIL_SPACE_MM}mm; }
            </style>
          </head>
          <body>
            <h2>Biên bản bàn giao ca</h2>
            <p class="subtitle">${storeId.toUpperCase()} - ${shiftLabel}</p>

            <div class="section">
              <p class="section-title">Thông tin ca</p>
              <table>
                <tr><td>Thu ngân</td><td class="right">${escapeHtml(activeShift.cashierName)}</td></tr>
                <tr><td>Giờ mở ca</td><td class="right">${openedAtText}</td></tr>
                <tr><td>Giờ đóng ca</td><td class="right">${closedAtText}</td></tr>
              </table>
            </div>

            <div class="section">
              <p class="section-title">Doanh thu trong ca</p>
              <table>
              <tr><td>Tiền mặt</td><td class="right">${formatCurrency(
                closeShiftSummary.cashSales
              )} đ</td></tr>
              <tr><td>Chuyển khoản</td><td class="right">${formatCurrency(
                closeShiftSummary.transferSales
              )} đ</td></tr>
              <tr class="total"><td>Tổng doanh thu</td><td class="right">${formatCurrency(
                closeShiftSummary.totalSales
              )} đ</td></tr>
              <tr class="strong"><td>Nước đã bán (ly)</td><td class="right">${formatCurrency(
                closeShiftDrinkItems
              )}</td></tr>
              <tr class="strong"><td>Bánh đã bán (món)</td><td class="right">${formatCurrency(
                closeShiftBakeryItems
              )}</td></tr>
              </table>
            </div>

            <div class="section">
              <p class="section-title">Thu / chi trong ca</p>
              <table>
              <tr><td>Phiếu thu</td><td class="right">${formatCurrency(
                closeShiftSummary.incomeVouchers
              )} đ</td></tr>
              <tr><td>Phiếu chi</td><td class="right">-${formatCurrency(
                closeShiftSummary.expenseVouchers
              )} đ</td></tr>
              </table>
            </div>

            <div class="section">
              <p class="section-title">Bàn giao tiền mặt</p>
              <table>
              <tr><td>Tiền đầu ca</td><td class="right">${formatCurrency(
                activeShift.openingCash || 0
              )} đ</td></tr>
              <tr><td>Doanh thu két</td><td class="right">${formatCurrency(
                reconciledClosingCash
              )} đ</td></tr>
              <tr class="strong"><td>${shiftTill?.amount != null ? 'Bàn giao dự kiến' : 'Bàn giao thực tế'}</td><td class="right">${formatCurrency(
                handoverAmount
              )} đ</td></tr>
              ${tillRowsHtml(shiftTill)}
              <tr><td>Chênh lệch (${diffInfo.label})</td><td class="right">${formatCurrency(
                diffInfo.amount
              )} đ</td></tr>
              </table>
            </div>
            ${endOfDaySection}
            ${dailyProductReportHtml(dailyProducts)}
            ${
              finalClosingNote
                ? `<div class="section"><p class="section-title">Ghi chú</p><p>${escapeHtml(finalClosingNote)}</p></div>`
                : ""
            }
            <div class="line"></div>
            <p style="text-align:center">Cảm ơn!</p>
            <div class="tail-space"></div>
          </body>
        </html>
      `;

}
