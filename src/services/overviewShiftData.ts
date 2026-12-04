export type OverviewShiftData = {
  shiftNumber?: number | null;
  id: string;
  cashierName?: string;
  shiftType: "shift_1" | "shift_2" | "shift_3" | "single";
  status: "open" | "closed";
  openedAt?: { seconds: number };
  closingCash?: number | null;
};

export type OverviewShiftSummary = {
  totalSales: number;
  cashSales: number;
  transferSales: number;
  completedBills: number;
  cancelledBills: number;
  incomeVouchers: number;
  expenseVouchers: number;
  expectedClosingCash: number;
  cupCount?: number;
  peopleCount?: number;
};

export type OverviewCupBill = {
  status?: "completed" | "cancelled";
  items?: Array<{
    menuId?: string;
    quantity?: number;
    countsAsCup?: boolean | null;
    price?: number;
  }>;
};

export type OverviewCupProductCodes = ReadonlySet<string> & {
  correctedCodes?: ReadonlySet<string>;
};

export function isOverviewCup(
  item: { menuId?: string; countsAsCup?: boolean | null },
  productCodes: OverviewCupProductCodes,
): boolean {
  const code = item.menuId || "";
  if (item.countsAsCup === true) return true;
  if (item.countsAsCup === false) return productCodes.correctedCodes?.has(code) === true;
  return productCodes.has(code);
}

export type OverviewShiftRevenue = {
  shift: OverviewShiftData;
  summary: OverviewShiftSummary;
  variance: number | null;
};

export const getShiftLabel = (shiftType: OverviewShiftData["shiftType"]) => {
  if (shiftType === "shift_1") return "Ca 1";
  if (shiftType === "shift_2") return "Ca 2";
  if (shiftType === "shift_3") return "Ca 3";
  return "Ca đơn";
};

export function countCupsForOverview(
  bills: OverviewCupBill[],
  fallbackCupProductCodes: OverviewCupProductCodes = new Set(),
  excludedProductCodes: ReadonlySet<string> = new Set(),
): number {
  return bills
    .filter((bill) => bill.status !== "cancelled")
    .flatMap((bill) => bill.items || [])
    .filter((item) => {
      const menuId = item.menuId || "";
      if (menuId && excludedProductCodes.has(menuId)) return false;
      return isOverviewCup(item, fallbackCupProductCodes);
    })
    .reduce((total, item) => {
      const quantity = Number(item.quantity || 0);
      return total + (Number.isFinite(quantity) && quantity > 0 ? quantity : 0);
    }, 0);
}

export function countBakeryForOverview(
  bills: OverviewCupBill[],
  bakeryProductCodes: ReadonlySet<string> = new Set(),
): number {
  return bills
    .filter((bill) => bill.status !== "cancelled")
    .flatMap((bill) => bill.items || [])
    .filter((item) => Boolean(item.menuId) && bakeryProductCodes.has(item.menuId || ""))
    .reduce((total, item) => {
      const quantity = Number(item.quantity || 0);
      return total + (Number.isFinite(quantity) && quantity > 0 ? quantity : 0);
    }, 0);
}

export function orderOverviewShiftRevenueRows(
  rows: OverviewShiftRevenue[],
): OverviewShiftRevenue[] {
  return [...rows].sort((left, right) => {
    if (left.shift.status !== right.shift.status) {
      return left.shift.status === "open" ? -1 : 1;
    }
    return (right.shift.openedAt?.seconds || 0) - (left.shift.openedAt?.seconds || 0);
  });
}
