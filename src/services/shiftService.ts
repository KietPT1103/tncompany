import { ApiTimestamp, posRequest } from "@/services/posApi";
import { Bill } from "./billService";
import { CashVoucher, transferOutForShifts } from "./cashVoucherService";
import type { TakeawayShiftReport } from '@/features/stores/takeawayShiftReport';
export type ShiftType = "shift_1" | "shift_2" | "shift_3" | "single";
export type ShiftStatus = "open" | "closed";
export type CashierShift = { id: string; storeId: string; cashierUid: string; cashierName: string; shiftType: ShiftType; status: ShiftStatus; businessCycleId?: string | null; businessDate?: string | null; shiftNumber?: number | null; isFinalShift?: boolean; cycleShiftCount?: number | null; isPreviousDay?: boolean; openedAt?: ApiTimestamp; openingCash: number; openNote?: string; openedByDeviceId?: string; openedByDeviceName?: string; closedAt?: ApiTimestamp; closingCash?: number | null; closeNote?: string; expectedClosingCash?: number | null; cashSales?: number; transferSales?: number; totalSales?: number; completedBills?: number; cancelledBills?: number; cancelledAmount?: number };
export type ShiftOpenInput = { storeId: string; cashierUid: string; cashierName: string; shiftType: ShiftType; openingCash: number; openNote?: string; deviceId: string; deviceName: string; confirmReopen?: boolean };
export type ShiftSummary = { cashSales: number; transferSales: number; totalSales: number; completedBills: number; cancelledBills: number; cancelledAmount: number; incomeVouchers: number; expenseVouchers: number; netCashFlow: number; expectedClosingCash: number };
export function summarizeBillsForShift(bills: Bill[], openingCash: number, vouchers: CashVoucher[] = []): ShiftSummary { const completed=bills.filter(b=>b.status!=="cancelled"),cancelled=bills.filter(b=>b.status==="cancelled");const cashSales=completed.filter(b=>b.paymentMethod!=="transfer").reduce((s,b)=>s+(b.total||0),0);const transferSales=completed.filter(b=>b.paymentMethod==="transfer").reduce((s,b)=>s+(b.total||0),0);const totalSales=completed.reduce((s,b)=>s+(b.total||0),0),cancelledAmount=cancelled.reduce((s,b)=>s+(b.total||0),0);const included=vouchers.filter(v=>!v.isCancelled&&v.includeInCashFlow!==false);const incomeVouchers=included.filter(v=>v.type==="income").reduce((s,v)=>s+(v.amount||0),0);const expenseVouchers=included.filter(v=>v.type==="expense").reduce((s,v)=>s+(v.amount||0),0);return{cashSales,transferSales,totalSales,completedBills:completed.length,cancelledBills:cancelled.length,cancelledAmount,incomeVouchers,expenseVouchers,netCashFlow:totalSales+incomeVouchers-expenseVouchers,expectedClosingCash:openingCash+cashSales+incomeVouchers-expenseVouchers}; }
export function getShiftHandoverAmount(summary: ShiftSummary): number {
  return Math.max(0, summary.cashSales + summary.incomeVouchers - summary.expenseVouchers);
}
export async function getOpenShiftByCashier(storeId: string, cashierUid: string) { return (await posRequest<{ item: CashierShift | null }>("shifts", {}, { storeId, cashierUid })).item; }
export async function getShiftsForReport(options: { storeId: string; startDate: Date; endDate: Date; shiftType: ShiftType }) { return (await posRequest<{ items: CashierShift[] }>("shifts", {}, options)).items; }
export async function openShift(input: ShiftOpenInput) { return posRequest<{item:CashierShift;alreadyOpen:boolean}>("shifts",{method:"POST",body:JSON.stringify(input)}); }
export async function closeShift(id: string, payload: { storeId: string; closingCash: number; closeNote?: string; expectedOpenedAt?: Date; summary: ShiftSummary; confirmMissingShifts?: boolean }) {
  if (!payload.storeId.trim()) throw new Error("Chưa xác định quầy kết ca.");
  return posRequest<{ report?: TakeawayShiftReport; dailyProducts?: TakeawayShiftReport['dailyProducts']; transferOut?: number }>("shifts",{method:"PATCH",body:JSON.stringify({id,...payload})});
}
export async function getTakeawayClosingReport(storeId: string, id: string) {
  return (await posRequest<{ report: TakeawayShiftReport }>('shifts', {}, { storeId, id, closingReport: 1 })).report;
}

export async function getOpeningCashMinimum(storeId: string) {
  return (await posRequest<{ minimum: number | null }>("shifts", {}, { storeId, openingMinimum: 1 })).minimum;
}
export async function getShiftReopenWarning(storeId: string, cashierUid: string, shiftType: ShiftType) {
  return (await posRequest<{ item: CashierShift | null }>('shifts', {}, { storeId, cashierUid, shiftType, checkReopen: 1 })).item;
}
export type ShiftReviewBill = { id: string; table_number: string; total: number; status: string; payment_method: string; created_at: string };
export type ShiftReviewVoucher = { id: string; amount: number; voucher_type: string; happened_at: string; cancelled_at: string | null; include_in_cash_flow: number };
export type ShiftCorrectionHistory = { id: number; actor_name: string; reason: string; created_at: string; before_json: string; after_json: string; transfers_json: string };
export type ShiftReview = { shift: CashierShift; bills: ShiftReviewBill[]; vouchers: ShiftReviewVoucher[]; reviewToken: string; history: ShiftCorrectionHistory[] };
export async function getManagedShifts(storeId: string, date: string) {
  return (await posRequest<{ items: CashierShift[] }>('shift-management', {}, { storeId, date })).items;
}
export async function getShiftReview(storeId: string, id: string) {
  return posRequest<ShiftReview>('shift-review', {}, { storeId, id });
}
export async function correctShift(storeId: string, input: { id: string; openingCash?: number; openedAt: string; closedAt: string | null; reason: string; reviewed: boolean; reviewToken: string; transfers: { billId: string; targetShiftId: string }[] }) {
  return posRequest<{ updated: boolean; movedBills: number }>('shift-review', { method: 'PATCH', body: JSON.stringify({ storeId, ...input }) });
}

/** Raw closed cash already includes incoming vouchers. Only source withdrawals are derived. */
const netCashFlow = (summary: ShiftSummary) => summary.cashSales + summary.incomeVouchers - summary.expenseVouchers;

// Bậu offsets shifts across the day. A shortage is reported separately, not deducted from the amount due.
export function bauHandoverDue(expected: number, difference: number) {
  return expected + Math.max(0, difference);
}

export function reconcileDailyCash(shifts: CashierShift[], bills: Bill[], vouchers: CashVoucher[], includeShortages: boolean) {
  let difference = 0;
  let expectedHandover = -transferOutForShifts(vouchers, shifts.map(shift => shift.id));
  for (const shift of shifts) {
    const summary = summarizeBillsForShift(
      bills.filter(b => b.shiftId === shift.id),
      Number(shift.openingCash || 0),
      vouchers.filter(v => v.shiftId === shift.id),
    );
    expectedHandover += netCashFlow(summary);
    if (shift.status !== 'closed' || shift.closingCash == null) continue;
    const delta = shift.closingCash - summary.expectedClosingCash;
    difference += includeShortages ? delta : Math.max(0, delta);
  }
  return { difference, expectedHandover };
}

function getRawShiftHandover(shift: CashierShift, bills: Bill[], vouchers: CashVoucher[]): number {
  const base = shift.status === "closed" && shift.closingCash !== null && shift.closingCash !== undefined
    ? Number(shift.closingCash) - Number(shift.openingCash || 0)
    : netCashFlow(summarizeBillsForShift(bills.filter(b => b.shiftId === shift.id), 0, vouchers.filter(v => v.shiftId === shift.id)));
  return base - transferOutForShifts(vouchers, [shift.id]);
}

export function getAdjustedShiftHandover(shift: CashierShift, bills: Bill[], vouchers: CashVoucher[]): number {
  return Math.max(0, getRawShiftHandover(shift, bills, vouchers));
}

/**
 * Include single shifts and legacy unassigned entries without counting related receiver income twice.
 * By default a short shift counts as 0; with netShifts its shortage offsets other shifts (Disco daily sheet).
 */
export function getDailyAdjustedHandover(shifts: CashierShift[], bills: Bill[], vouchers: CashVoucher[], includeUnlisted = false, netShifts = false): number {
  const ids = new Set(shifts.map(shift => shift.id));
  const unassigned = (shiftId?: string) => !shiftId || (includeUnlisted && !ids.has(shiftId));
  const remainder = summarizeBillsForShift(bills.filter(bill => unassigned(bill.shiftId)), 0, vouchers.filter(voucher => unassigned(voucher.shiftId)));
  if (netShifts) {
    return shifts.reduce((sum, shift) => sum + getRawShiftHandover(shift, bills, vouchers), 0) + netCashFlow(remainder);
  }
  return shifts.reduce((sum, shift) => sum + getAdjustedShiftHandover(shift, bills, vouchers), 0) + getShiftHandoverAmount(remainder);
}

export async function getUnassignedBills(storeId: string, date: string) {
  return (await posRequest<{ items: ShiftReviewBill[] }>('unassigned-bills', {}, { storeId, date })).items;
}
export async function assignUnassignedBills(storeId: string, input: { id: string; billIds: string[]; reason: string; reviewed: boolean }) {
  return posRequest<{ updated: boolean; movedBills: number }>('unassigned-bills', { method: 'PATCH', body: JSON.stringify({ storeId, ...input }) });
}
