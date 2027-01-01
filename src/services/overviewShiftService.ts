import { posRequest } from "@/services/posApi";
import type { Bill } from "@/services/billService";
import { getAllBills } from "@/services/billService";
import type { CashVoucher } from "@/services/cashVoucherService";
import { getAllCashVouchers } from "@/services/cashVoucherService";
import {
  getShiftsForReport,
  summarizeBillsForShift,
  type CashierShift,
  type ShiftSummary,
  type ShiftType,
} from "@/services/shiftService";
import {
  countBakeryForOverview,
  countCupsForOverview,
  orderOverviewShiftRevenueRows,
  type OverviewCupProductCodes,
  type OverviewShiftRevenue,
} from "./overviewShiftData";

export type OverviewWeeklyQuantityRow = {
  dateKey: string;
  date: Date;
  shifts: Record<Exclude<ShiftType, "single">, { cups: number; bakery: number; revenue: number }>;
};

const toLocalDateKey = (date: Date) =>
  [date.getFullYear(), date.getMonth() + 1, date.getDate()]
    .map((part) => String(part).padStart(2, "0"))
    .join("-");

export const OVERVIEW_SHIFT_TYPES: Array<Exclude<ShiftType, "single">> = [
  "shift_1",
  "shift_2",
  "shift_3",
];

export function buildOverviewShiftRevenueRows(
  shifts: CashierShift[],
  billsByShift: Record<string, Bill[]> = {},
  vouchersByShift: Record<string, CashVoucher[]> = {},
  fallbackCupProductCodes: OverviewCupProductCodes = new Set(),
): OverviewShiftRevenue[] {
  return orderOverviewShiftRevenueRows(shifts
    .map((shift) => {
      const bills = billsByShift[shift.id] || [];
      const summary = summarizeBillsForShift(
        bills,
        Number(shift.openingCash || 0),
        vouchersByShift[shift.id] || [],
      );
      const cupCount = countCupsForOverview(bills, fallbackCupProductCodes);
      const variance = shift.closingCash == null
        ? null
        : Number(shift.closingCash) - summary.expectedClosingCash;
      return {
        shift,
        summary: { ...summary, cupCount, peopleCount: cupCount },
        variance,
      };
    }));
}

export async function loadOverviewShifts({ storeId, startDate, endDate }: {
  storeId: string; startDate: Date; endDate: Date;
}) {
  const range = { storeId, startDate, endDate };
  const response = await posRequest<{ items?: CashierShift[]; item?: CashierShift | null }>(
    "shifts", {}, { ...range, shiftType: "all" },
  );
  if (Array.isArray(response.items)) return response.items;
  // Older POS servers interpret unknown shift types as an open-shift lookup.
  if (!("item" in response)) throw new Error("Invalid shift report response");
  const shifts: CashierShift[] = [];
  for (const shiftType of [...OVERVIEW_SHIFT_TYPES, "single" as const]) {
    shifts.push(...await getShiftsForReport({ ...range, shiftType }));
  }
  return shifts;
}

export async function loadOverviewShiftRevenue(options: {
  storeId: string;
  startDate: Date;
  endDate: Date;
  cupProductCodes?: OverviewCupProductCodes;
  includeSingleShifts?: boolean;
}) {
  const shifts = (await loadOverviewShifts(options))
    .filter(shift => options.includeSingleShifts || shift.shiftType !== "single");
  const bills: Bill[] = [];
  const vouchers: CashVoucher[] = [];
  for (let i = 0; i < shifts.length; i += 50) {
    const batch = { storeId: options.storeId, shiftIds: shifts.slice(i, i + 50).map(s => s.id) };
    const [sales, cash] = await Promise.all([
      getAllBills({ ...batch, includeCancelled: true }),
      getAllCashVouchers(batch),
    ]);
    bills.push(...sales);
    vouchers.push(...cash);
  }
  return buildReportShiftRows({ shifts, bills, vouchers }, options.cupProductCodes);
}

function groupByShift<T extends { shiftId?: string }>(items: T[]) {
  const groups: Record<string, T[]> = Object.create(null);
  for (const item of items) {
    if (item.shiftId) (groups[item.shiftId] ??= []).push(item);
  }
  return groups;
}

export function buildReportShiftRows(
  report: { shifts: CashierShift[]; bills: Bill[]; vouchers: CashVoucher[] },
  cups?: OverviewCupProductCodes,
) {
  return buildOverviewShiftRevenueRows(
    report.shifts, groupByShift(report.bills), groupByShift(report.vouchers), cups,
  );
}

export async function loadOverviewWeeklyQuantity(options: {
  storeId: string;
  startDate: Date;
  endDate: Date;
  cupProductCodes?: OverviewCupProductCodes;
  bakeryProductCodes?: ReadonlySet<string>;
}): Promise<OverviewWeeklyQuantityRow[]> {
  const shifts = (await loadOverviewShifts(options)).filter(shift => shift.shiftType !== "single");
  const bills = shifts.length ? await getAllBills({
    storeId: options.storeId,
    shiftIds: shifts.map(s => s.id),
    includeCancelled: true,
  }) : [];
  const billsByShift = groupByShift(bills);

  const rows = new Map<string, OverviewWeeklyQuantityRow>();
  for (let dayOffset = 0; dayOffset < 7; dayOffset += 1) {
    const date = new Date(options.startDate);
    date.setDate(date.getDate() + dayOffset);
    const dateKey = toLocalDateKey(date);
    rows.set(dateKey, {
      dateKey,
      date,
      shifts: {
        shift_1: { cups: 0, bakery: 0, revenue: 0 },
        shift_2: { cups: 0, bakery: 0, revenue: 0 },
        shift_3: { cups: 0, bakery: 0, revenue: 0 },
      },
    });
  }

  shifts.forEach((shift) => {
    if (shift.shiftType === "single" || !shift.openedAt?.seconds) return;
    const row = rows.get(shift.businessDate || toLocalDateKey(new Date(shift.openedAt.seconds * 1000)));
    if (!row) return;
    const shiftBills = billsByShift[shift.id] || [];
    row.shifts[shift.shiftType].revenue += summarizeBillsForShift(shiftBills, 0).totalSales;
    row.shifts[shift.shiftType].cups += countCupsForOverview(
      shiftBills,
      options.cupProductCodes,
      options.bakeryProductCodes,
    );
    row.shifts[shift.shiftType].bakery += countBakeryForOverview(
      shiftBills,
      options.bakeryProductCodes,
    );
  });

  return Array.from(rows.values());
}
