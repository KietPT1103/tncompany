import { shiftHandoverReportHtml, type EndOfDayHandover } from './shiftHandoverReport';
import { closingTill, type TakeawayShiftReport } from './takeawayShiftReport';

export function closedShiftHandoverHtml(report: TakeawayShiftReport, items: {drink: number; bakery: number}): string {
  const summary = report.summary;
  const handoverAmount = Math.max(0, summary.cashSales + summary.incomeVouchers - summary.expenseVouchers);
  const reconciledClosingCash = summary.expectedClosingCash;
  const difference = report.closingCash - reconciledClosingCash;
  const cycle = report.cycle;
  const endOfDayHandover: EndOfDayHandover | null = cycle ? {
    ...cycle, shifts: {shift_1: 0, shift_2: 0, shift_3: 0},
    total: cycle.actualHandover, expectedTotal: cycle.expectedHandover,
  } : null;
  cycle?.shifts.forEach(shift => {
    if (endOfDayHandover && shift.number >= 1 && shift.number <= 3)
      endOfDayHandover.shifts[`shift_${shift.number}` as 'shift_1' | 'shift_2' | 'shift_3'] = shift.actualHandover;
  });
  const dateText = (value: string) => new Date(value.replace(' ', 'T') + '+07:00').toLocaleString('vi-VN', {timeZone: 'Asia/Ho_Chi_Minh'});
  return shiftHandoverReportHtml({
    ...closingTill(report),
    storeId: report.storeId, shiftLabel: report.shiftLabel || `Ca ${report.shiftNumber}`,
    activeShift: {cashierName: report.cashierName, openingCash: report.openingCash},
    openedAtText: dateText(report.openedAt), closedAtText: dateText(report.closedAt),
    closeShiftSummary: summary, closeShiftDrinkItems: items.drink, closeShiftBakeryItems: items.bakery,
    reconciledClosingCash, handoverAmount,
    diffInfo: {label: difference > 0 ? 'Dư' : difference < 0 ? 'Thiếu' : 'Khớp', amount: Math.abs(difference)},
    endOfDayHandover, endOfDayTransferNotes: [], finalClosingNote: report.note,
    dailyProducts: report.dailyProducts,
  });
}
