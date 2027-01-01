import { getAllBills } from './billService';
import { getAllCashVouchers } from './cashVoucherService';
import { loadReportForShifts } from './dailyReportService';
import { loadOverviewShifts } from './overviewShiftService';

/** Fetch entire business-day shifts, retaining calendar fallback only for legacy unassigned rows. */
export async function loadOverviewReportData(options: { storeId: string; startDate: Date; endDate: Date }) {
  const shifts = await loadOverviewShifts(options);
  const shiftData = await loadReportForShifts(options.storeId, shifts);
  const [calendarBills, calendarVouchers] = await Promise.all([
    getAllBills({ ...options, unassignedOnly: true, includeCancelled: true }),
    getAllCashVouchers({ ...options, unassignedOnly: true }),
  ]);
  const businessDates = new Map<string, string>();
  shiftData.shifts.forEach(shift => {
    const opened = shift.openedAt?.seconds ? new Date(shift.openedAt.seconds * 1000) : null;
    const day = shift.businessDate || (opened
      ? `${opened.getFullYear()}-${String(opened.getMonth() + 1).padStart(2, '0')}-${String(opened.getDate()).padStart(2, '0')}`
      : null);
    if (day) businessDates.set(shift.id, day);
  });
  return {
    bills: Array.from(new Map([...calendarBills.filter(bill => !bill.shiftId), ...shiftData.bills].map(bill => [bill.id, bill])).values()),
    vouchers: Array.from(new Map([...calendarVouchers.filter(voucher => !voucher.shiftId), ...shiftData.vouchers].map(voucher => [voucher.id, voucher])).values()),
    shifts: shiftData.shifts,
    businessDates,
  };
}
