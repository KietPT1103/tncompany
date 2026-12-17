import { getAllBills, type Bill } from './billService';
import { getAllCashVouchers, type CashVoucher } from './cashVoucherService';
import { getAdjustedShiftHandover, getShiftsForReport, type CashierShift, type ShiftSummary, type ShiftType } from './shiftService';

import { tillSummary } from '../features/stores/tillReserve';

export function getDailyCashNet(
  summary: Pick<ShiftSummary, 'totalSales' | 'transferSales' | 'expenseVouchers'>,
) {
  return summary.totalSales - summary.transferSales - summary.expenseVouchers;
}

export function getDailyTillSummary(
  shifts: CashierShift[], bills: Bill[], vouchers: CashVoucher[], totalHandover: number, reserve: number
) {
  return tillSummary(shifts.map(shift => ({
    number: shift.shiftNumber ?? (shift.shiftType === 'single' ? null : Number(shift.shiftType.slice(6))),
    openingCash: shift.openingCash,
    actualHandover: getAdjustedShiftHandover(shift, bills, vouchers),
  })), reserve, totalHandover);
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
  const shiftIds = shifts.map(shift => shift.id);
  const [shiftBills, shiftVouchers] = await Promise.all([
    shiftIds.length ? getAllBills({ storeId, shiftIds, includeCancelled: true }) : [],
    shiftIds.length ? getAllCashVouchers({ storeId, shiftIds, includeSourceTransfers: true }) : [],
  ]);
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
