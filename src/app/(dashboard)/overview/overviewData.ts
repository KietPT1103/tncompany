import { isOverviewCup, type OverviewCupProductCodes } from "../../../services/overviewShiftData.ts";
import { DISCO_GIFT_NOTE } from "../../../features/stores/discoGiftPromotion.ts";

export type OverviewBill = {
  id: string;
  shiftId?: string;
  total: number;
  status?: "completed" | "cancelled";
  createdAt?: { seconds: number };
  paymentMethod?: "cash" | "transfer";
  orderSource?: "pos" | "bar";
  cashierName?: string;
  tableNumber?: string;
  items: Array<{
    menuId?: string;
    name: string;
    quantity: number;
    lineTotal: number;
    giftForMenuId?: string;
    note?: string;
    countsAsCup?: boolean | null;
  }>;
};

export type OverviewVoucher = {
  shiftId?: string;
  type: "income" | "expense";
  amount: number;
  isCancelled?: boolean;
  includeInCashFlow?: boolean;
  happenedAt?: { seconds: number };
  createdAt?: { seconds: number };
};

export type SalesPoint = {
  key: string;
  label: string;
  revenue: number;
  orders: number;
  customers: number;
};

export type ProductPerformance = {
  name: string;
  quantity: number;
  revenue: number;
};

export type OverviewRangePreset =
  | "today"
  | "yesterday"
  | "last7Days"
  | "thisMonth"
  | "lastMonth"
  | "custom";

export type OverviewCustomRange = {
  startDate: Date;
  endDate: Date;
};

export type OverviewDateRanges = {
  startDate: Date;
  endDate: Date;
  previousStartDate: Date;
  previousEndDate: Date;
};

export type OverviewSnapshot = {
  totalRevenue: number;
  orderCount: number;
  customerCount: number;
  cupCount: number;
  giftCupCount: number;
  bakeryCount: number;
  cancelledCount: number;
  averageOrder: number;
  itemsSold: number;
  salesSeries: SalesPoint[];
  hourlySeries: SalesPoint[];
  topProducts: ProductPerformance[];
  bakeryProducts: ProductPerformance[];
  paymentTotals: { cash: number; transfer: number };
  recentBills: OverviewBill[];
};

export type OverviewVoucherTotals = {
  income: number;
  expense: number;
};

const toDateKey = (date: Date) => {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, "0");
  const day = String(date.getDate()).padStart(2, "0");
  return `${year}-${month}-${day}`;
};

const toBillDate = (bill: OverviewBill) =>
  bill.createdAt?.seconds ? new Date(bill.createdAt.seconds * 1000) : null;

const toVoucherDate = (voucher: OverviewVoucher) => {
  const timestamp = voucher.happenedAt?.seconds ? voucher.happenedAt : voucher.createdAt;
  return timestamp?.seconds ? new Date(timestamp.seconds * 1000) : null;
};

const isWithinRange = (date: Date, startDate: Date, endDate: Date) =>
  date.getTime() >= startDate.getTime() && date.getTime() <= endDate.getTime();

const reportDate = (shiftId: string | undefined, calendarDate: Date | null, businessDates?: ReadonlyMap<string, string>) => {
  if (!businessDates || !shiftId) return calendarDate;
  const day = businessDates.get(shiftId);
  return day ? new Date(`${day}T12:00:00`) : null;
};

const startOfDay = (value: Date) => {
  const date = new Date(value);
  date.setHours(0, 0, 0, 0);
  return date;
};

const endOfDay = (value: Date) => {
  const date = new Date(value);
  date.setHours(23, 59, 59, 999);
  return date;
};

export function calculateOverviewVoucherTotals(
  vouchers: OverviewVoucher[],
  startDate: Date,
  endDate: Date,
  businessDates?: ReadonlyMap<string, string>,
): OverviewVoucherTotals {
  return vouchers.filter((voucher) => {
    const date = reportDate(voucher.shiftId, toVoucherDate(voucher), businessDates);
    return !voucher.isCancelled && voucher.includeInCashFlow !== false && date ? isWithinRange(date, startDate, endDate) : false;
  }).reduce<OverviewVoucherTotals>((totals, voucher) => {
    totals[voucher.type] += Number(voucher.amount || 0);
    return totals;
  }, { income: 0, expense: 0 });
}

export function getOverviewDateRanges(
  preset: OverviewRangePreset,
  now = new Date(),
  customRange?: OverviewCustomRange,
): OverviewDateRanges {
  if (preset === "custom" && customRange) {
    const startDate = startOfDay(customRange.startDate);
    const endDate = endOfDay(customRange.endDate);
    const normalizedStart = startDate <= endDate ? startDate : startOfDay(customRange.endDate);
    const normalizedEnd = startDate <= endDate ? endDate : endOfDay(customRange.startDate);
    const dayCount = Math.round(
      (startOfDay(normalizedEnd).getTime() - normalizedStart.getTime()) / 86_400_000,
    ) + 1;
    const previousEndDate = new Date(normalizedStart);
    previousEndDate.setDate(previousEndDate.getDate() - 1);
    const previousStartDate = new Date(previousEndDate);
    previousStartDate.setDate(previousStartDate.getDate() - dayCount + 1);

    return {
      startDate: normalizedStart,
      endDate: normalizedEnd,
      previousStartDate: startOfDay(previousStartDate),
      previousEndDate: endOfDay(previousEndDate),
    };
  }

  if (preset === "today" || preset === "yesterday") {
    const selectedDay = new Date(now);
    if (preset === "yesterday") selectedDay.setDate(selectedDay.getDate() - 1);

    const comparisonDay = new Date(selectedDay);
    comparisonDay.setDate(comparisonDay.getDate() - 1);

    return {
      startDate: startOfDay(selectedDay),
      endDate: endOfDay(selectedDay),
      previousStartDate: startOfDay(comparisonDay),
      previousEndDate: endOfDay(comparisonDay),
    };
  }

  if (preset === "last7Days") {
    const startDate = startOfDay(now);
    startDate.setDate(startDate.getDate() - 6);

    const previousEndDate = new Date(startDate.getTime() - 1);
    const previousStartDate = startOfDay(previousEndDate);
    previousStartDate.setDate(previousStartDate.getDate() - 6);

    return {
      startDate,
      endDate: endOfDay(now),
      previousStartDate,
      previousEndDate,
    };
  }

  const year = now.getFullYear();
  const month = now.getMonth();

  if (preset === "thisMonth") {
    const finalDayOfPreviousMonth = new Date(year, month, 0).getDate();
    const comparisonDay = Math.min(now.getDate(), finalDayOfPreviousMonth);

    return {
      startDate: new Date(year, month, 1, 0, 0, 0, 0),
      endDate: endOfDay(now),
      previousStartDate: new Date(year, month - 1, 1, 0, 0, 0, 0),
      previousEndDate: new Date(
        year,
        month - 1,
        comparisonDay,
        23,
        59,
        59,
        999,
      ),
    };
  }

  return {
    startDate: new Date(year, month - 1, 1, 0, 0, 0, 0),
    endDate: new Date(year, month, 0, 23, 59, 59, 999),
    previousStartDate: new Date(year, month - 2, 1, 0, 0, 0, 0),
    previousEndDate: new Date(year, month - 1, 0, 23, 59, 59, 999),
  };
}

export function calculatePercentageChange(current: number, previous: number) {
  if (previous === 0) return current === 0 ? 0 : null;
  return ((current - previous) / previous) * 100;
}

export function getOverviewComparisonLabel(
  preset: OverviewRangePreset,
  previousStartDate: Date,
  previousEndDate: Date,
) {
  const formatDate = (date: Date) => date.toLocaleDateString("vi-VN", {
    day: "2-digit",
    month: "2-digit",
    year: "numeric",
  });
  if (preset === "today") return `hôm qua (${formatDate(previousStartDate)})`;
  if (preset === "yesterday") return `hôm kia (${formatDate(previousStartDate)})`;
  if (preset === "last7Days") return "7 ngày trước";
  if (preset === "thisMonth") return "tháng trước (cùng số ngày)";
  if (preset === "lastMonth") return "tháng trước đó";
  return `${formatDate(previousStartDate)} - ${formatDate(previousEndDate)}`;
}

export function buildOverviewSnapshot(
  bills: OverviewBill[],
  startDate: Date,
  endDate: Date,
  bakeryProductCodes: ReadonlySet<string> = new Set(),
  cupProductCodes: OverviewCupProductCodes = new Set(),
  businessDates?: ReadonlyMap<string, string>,
): OverviewSnapshot {
  const points = new Map<string, SalesPoint>();
  const cursor = new Date(startDate);
  cursor.setHours(0, 0, 0, 0);
  const lastDay = new Date(endDate);
  lastDay.setHours(0, 0, 0, 0);

  while (cursor.getTime() <= lastDay.getTime()) {
    const key = toDateKey(cursor);
    points.set(key, {
      key,
      label: cursor.toLocaleDateString("vi-VN", {
        day: "2-digit",
        month: "2-digit",
      }),
      revenue: 0,
      orders: 0,
      customers: 0,
    });
    cursor.setDate(cursor.getDate() + 1);
  }

  const hourlyPoints = new Map<string, SalesPoint>();
  for (let hour = 0; hour < 24; hour += 1) {
    const key = String(hour).padStart(2, "0");
    hourlyPoints.set(key, {
      key,
      label: `${key}:00`,
      revenue: 0,
      orders: 0,
      customers: 0,
    });
  }

  const scopedBills = bills.filter((bill) => {
    const date = reportDate(bill.shiftId, toBillDate(bill), businessDates);
    return date ? isWithinRange(date, startDate, endDate) : false;
  });
  const completedBills = scopedBills.filter((bill) => bill.status !== "cancelled");
  const productTotals = new Map<string, ProductPerformance>();
  const bakeryProductTotals = new Map<string, ProductPerformance>();
  const paymentTotals = { cash: 0, transfer: 0 };
  let customerCount = 0;
  let bakeryCount = 0;
  let giftCupCount = 0;

  completedBills.forEach((bill) => {
    const billCustomerCount = bill.items.reduce((total, item) => {
      if (!isOverviewCup(item, cupProductCodes)) return total;
      const quantity = Number(item.quantity || 0);
      if (!Number.isFinite(quantity) || quantity <= 0) return total;
      // Saved bills retain the promotion note but omit giftForMenuId.
      if (item.lineTotal === 0 && (item.giftForMenuId || item.note?.trim() === DISCO_GIFT_NOTE)) {
        giftCupCount += quantity;
      }
      return total + quantity;
    }, 0);
    customerCount += billCustomerCount;

    const date = toBillDate(bill);
    const day = reportDate(bill.shiftId, date, businessDates);
    if (day) {
      const point = points.get(toDateKey(day));
      if (point) {
        point.revenue += Number(bill.total || 0);
        point.orders += 1;
        point.customers += billCustomerCount;
      }

    }
    if (date) {
      const hourKey = String(date.getHours()).padStart(2, "0");
      const hourlyPoint = hourlyPoints.get(hourKey);
      if (hourlyPoint) {
        hourlyPoint.revenue += Number(bill.total || 0);
        hourlyPoint.orders += 1;
        hourlyPoint.customers += billCustomerCount;
      }
    }

    paymentTotals[bill.paymentMethod === "transfer" ? "transfer" : "cash"] +=
      Number(bill.total || 0);

    bill.items.forEach((item) => {
      const name = item.name.trim() || "Sản phẩm chưa đặt tên";
      const current = productTotals.get(name) || { name, quantity: 0, revenue: 0 };
      current.quantity += Number(item.quantity || 0);
      current.revenue += Number(item.lineTotal || 0);
      productTotals.set(name, current);
      if (item.menuId && bakeryProductCodes.has(item.menuId)) {
        const quantity = Number(item.quantity || 0);
        if (Number.isFinite(quantity) && quantity > 0) bakeryCount += quantity;
        const bakeryCurrent = bakeryProductTotals.get(name) || { name, quantity: 0, revenue: 0 };
        bakeryCurrent.quantity += quantity;
        bakeryCurrent.revenue += Number(item.lineTotal || 0);
        bakeryProductTotals.set(name, bakeryCurrent);
      }
    });
  });

  const totalRevenue = completedBills.reduce(
    (total, bill) => total + Number(bill.total || 0),
    0,
  );
  const itemsSold = completedBills.reduce(
    (total, bill) =>
      total + bill.items.reduce((sum, item) => sum + Number(item.quantity || 0), 0),
    0,
  );

  return {
    totalRevenue,
    orderCount: completedBills.length,
    customerCount,
    cupCount: customerCount,
    giftCupCount,
    bakeryCount,
    cancelledCount: scopedBills.length - completedBills.length,
    averageOrder: completedBills.length ? totalRevenue / completedBills.length : 0,
    itemsSold,
    salesSeries: Array.from(points.values()),
    hourlySeries: Array.from(hourlyPoints.values()),
    topProducts: Array.from(productTotals.values())
      .sort((left, right) => right.quantity - left.quantity || right.revenue - left.revenue)
      .slice(0, 10),
    bakeryProducts: Array.from(bakeryProductTotals.values())
      .sort((left, right) => right.quantity - left.quantity || right.revenue - left.revenue)
      .slice(0, 10),
    paymentTotals,
    recentBills: [...scopedBills]
      .sort(
        (left, right) =>
          (right.createdAt?.seconds || 0) - (left.createdAt?.seconds || 0),
      )
      .slice(0, 7),
  };
}
