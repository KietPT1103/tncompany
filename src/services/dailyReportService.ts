import { getBills } from './billService';
import { getAllCashVouchers } from './cashVoucherService';
import { getShiftsForReport, type ShiftType } from './shiftService';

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
  const [shiftBills, shiftVouchers, dayBills, dayVouchers] = await Promise.all([
    shiftIds.length ? getBills({ storeId, shiftIds, includeCancelled: true, limitCount: 2000 }) : [],
    shiftIds.length ? getAllCashVouchers({ storeId, shiftIds, includeSourceTransfers: true }) : [],
    shiftType === 'all' ? getBills({ storeId, startDate, endDate, includeCancelled: true, limitCount: 2000 }) : [],
    shiftType === 'all' ? getAllCashVouchers({ storeId, startDate, endDate }) : [],
  ]);
  // Assigned transactions follow their shift, including sales after midnight.
  // Only legacy transactions without a shift fall back to their calendar date.
  const bills = [...shiftBills, ...dayBills.filter(bill => !bill.shiftId)];
  const vouchers = [...shiftVouchers, ...dayVouchers.filter(voucher => !voucher.shiftId)];
  return {
    shifts,
    bills: Array.from(new Map(bills.map(bill => [bill.id, bill])).values()),
    vouchers: Array.from(new Map(vouchers.map(voucher => [voucher.id, voucher])).values()),
  };
}
