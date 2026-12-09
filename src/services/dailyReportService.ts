import { getAllBills } from './billService';
import { getAllCashVouchers, transferOutForShifts, type CashVoucher } from './cashVoucherService';
import { getShiftsForReport, type CashierShift, type ShiftType } from './shiftService';

const STANDARD_TILL_RESERVE = 1_000_000;

export function showsStandardDailyHandover(storeName: string | undefined, shiftType: ShiftType | 'all'): boolean {
  return shiftType === 'all' && storeName?.trim().normalize().toLowerCase() === 'bậu';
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
