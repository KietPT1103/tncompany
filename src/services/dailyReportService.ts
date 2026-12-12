import { getAllBills, type Bill } from './billService';
import { getAllCashVouchers, transferOutForShifts, type CashVoucher } from './cashVoucherService';
import { getAdjustedShiftHandover, getShiftsForReport, type CashierShift, type ShiftType } from './shiftService';

import { STANDARD_TILL_RESERVE, isBauStore, tillSummary, type TillDisplay } from '../features/stores/tillReserve';

export function getDailyTillSummary(
  shifts: CashierShift[], bills: Bill[], vouchers: CashVoucher[], totalHandover: number, display: TillDisplay = 'details'
) {
  return tillSummary(shifts.map(shift => ({
    number: shift.shiftNumber ?? (shift.shiftType === 'single' ? null : Number(shift.shiftType.slice(6))),
    openingCash: shift.openingCash,
    actualHandover: getAdjustedShiftHandover(shift, bills, vouchers),
  })), display, totalHandover);
}

export function showsStandardDailyHandover(
  storeName: string | undefined, shiftType: ShiftType | 'all', shifts: CashierShift[]
): boolean {
  return shiftType === 'all' && isBauStore(storeName) && shifts.some(shift =>
    shift.openingCash < STANDARD_TILL_RESERVE ||
    (shift.status === 'closed' && shift.closingCash != null && shift.closingCash < STANDARD_TILL_RESERVE)
  );
}

export function getStandardDailyHandoverBalance(
  storeId: string,
  shifts: CashierShift[],
  vouchers: CashVoucher[]
): number | null {
  const dayShifts = shifts.filter(shift => shift.storeId === storeId);
  const hasFinalShift = dayShifts.some(shift => shift.businessCycleId ? shift.isFinalShift : shift.shiftType === 'shift_3');
  if (!hasFinalShift) return null;

  let firstShift = dayShifts[0];
  let cashMovement = 0;
  for (const shift of dayShifts) {
    if (shift.status !== 'closed' || shift.closingCash == null) return null;
    if ((shift.openedAt?.seconds ?? Infinity) < (firstShift.openedAt?.seconds ?? Infinity)) {
      firstShift = shift;
    }
    cashMovement += shift.closingCash - shift.openingCash;
  }

  // Carry the day's initial float once and remove transfers already counted in the receiving shift.
  const transferOut = transferOutForShifts(vouchers, dayShifts.map(shift => shift.id));
  return firstShift.openingCash + cashMovement - transferOut - STANDARD_TILL_RESERVE;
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
