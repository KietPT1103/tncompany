import { getAllBills, type Bill } from './billService';
import { getAllCashVouchers, transferOutForShifts, type CashVoucher } from './cashVoucherService';
import { getAdjustedShiftHandover, getShiftsForReport, type CashierShift, type ShiftType } from './shiftService';

import { tillSummary } from '../features/stores/tillReserve';

export function getDailyTillSummary(
  shifts: CashierShift[], bills: Bill[], vouchers: CashVoucher[], totalHandover: number, reserve: number,
  { showClosingShortage = false } = {},
) {
  const summary = tillSummary(shifts.map(shift => ({
    number: shift.shiftNumber ?? (shift.shiftType === 'single' ? null : Number(shift.shiftType.slice(6))),
    openingCash: shift.openingCash,
    actualHandover: getAdjustedShiftHandover(shift, bills, vouchers),
  })), reserve, totalHandover);
  if (!showClosingShortage) return summary;

  const shortages = shifts.flatMap(shift => {
    if (shift.status !== 'closed' || shift.closingCash == null) return [];
    const remainingCash = shift.closingCash - transferOutForShifts(vouchers, [shift.id]);
    const shortage = reserve - remainingCash;
    return shortage > 0 ? [`(thiếu két ${shortage.toLocaleString('vi-VN')} đ)`] : [];
  });

  return shortages.length
    ? { amount: summary?.amount ?? totalHandover, notes: [...(summary?.notes ?? []), ...shortages] }
    : summary;
}

export async function loadDailyReportData(options: {
  storeId: string; startDate: Date; endDate: Date; shiftType: ShiftType | 'all';
}) {
  const { storeId, startDate, endDate, shiftType } = options;
  const types: ShiftType[] = shiftType === 'all'
    ? ['shift_1', 'shift_2', 'shift_3', 'single'] : [shiftType];
  const shifts = (await Promise.all(types.map(type =>
    getShiftsForReport({ storeId, startDate, endDate, shiftType: type })
  ))).flat();
  return loadReportForShifts(storeId, shifts);
}

export async function loadReportForShifts(storeId: string, shifts: CashierShift[]) {
  const shiftIds = shifts.map(shift => shift.id);
  // Bound encoded UUID lists for multi-month GET requests.
  const shiftBills: Bill[] = [];
  const shiftVouchers: CashVoucher[] = [];
  for (let i = 0; i < shiftIds.length; i += 50) {
    const batch = { storeId, shiftIds: shiftIds.slice(i, i + 50) };
    const [sales, cash] = await Promise.all([
      getAllBills({ ...batch, includeCancelled: true }),
      getAllCashVouchers({ ...batch, includeSourceTransfers: true }),
    ]);
    shiftBills.push(...sales);
    shiftVouchers.push(...cash);
  }
  // Calendar-only entries cannot establish which business day they belong to.
  // Keep this report strictly scoped to the selected day's shifts.
  const ids = new Set(shiftIds);
  const bills = shiftBills.filter(bill => !!bill.shiftId && ids.has(bill.shiftId));
  const vouchers = shiftVouchers.filter(voucher =>
    (!!voucher.shiftId && ids.has(voucher.shiftId)) ||
    (!!voucher.sourceShiftId && ids.has(voucher.sourceShiftId)));
  return {
    shifts,
    bills: Array.from(new Map(bills.map(bill => [bill.id, bill])).values()),
    vouchers: Array.from(new Map(vouchers.map(voucher => [voucher.id, voucher])).values()),
  };
}
