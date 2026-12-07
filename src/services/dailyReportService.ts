import { getAllBills } from './billService';
import { getAllCashVouchers } from './cashVoucherService';
import { getShiftsForReport, type CashierShift, type ShiftType } from './shiftService';

const STANDARD_TILL_RESERVE = 1_000_000;
const STANDARD_HANDOVER_STORES = new Set(['bậu', 'disco 1', 'cà go']);

export function showsStandardDailyHandover(storeName: string | undefined, shiftType: ShiftType | 'all'): boolean {
  if (shiftType !== 'all' || !storeName) return false;
  const name = storeName.trim().normalize().toLowerCase()
    .replace(/^disco[ _-]*1$/, 'disco 1')
    .replace(/\s+/g, ' ');
  return STANDARD_HANDOVER_STORES.has(name);
}

export function getFinalTillBalance(storeId: string, shifts: CashierShift[]): number | null {
  let finalShift: CashierShift | undefined;
  for (const shift of shifts) {
    if (shift.storeId !== storeId) continue;
    const isFinal = shift.businessCycleId ? shift.isFinalShift : shift.shiftType === 'shift_3';
    if (isFinal && (shift.openedAt?.seconds ?? 0) >= (finalShift?.openedAt?.seconds ?? 0)) {
      finalShift = shift;
    }
  }

  if (finalShift?.status !== 'closed' || finalShift.closingCash == null) return null;
  return finalShift.closingCash - STANDARD_TILL_RESERVE;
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
