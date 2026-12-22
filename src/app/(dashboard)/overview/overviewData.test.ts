import assert from "node:assert/strict";
import test from "node:test";
import {
  buildOverviewSnapshot,
  calculatePercentageChange,
  calculateOverviewVoucherTotals,
  getOverviewDateRanges,
  getOverviewComparisonLabel,
} from "./overviewData.ts";
import { getCupProductCodes, showsGiftCups } from "./overviewCupProducts.ts";
import { DISCO_GIFT_NOTE } from "../../../features/stores/discoGiftPromotion.ts";
import { countCupsForOverview } from "../../../services/overviewShiftData.ts";

const timestamp = (value: string) => ({
  seconds: Math.floor(new Date(value).getTime() / 1000),
});

test("only Disco 1 and 2 replace the bakery metric", () => {
  for (const name of ["Disco 1", " Disco 2 ", "DISCO-2", "Disco1"]) assert.ok(showsGiftCups("store", name));
  assert.ok(showsGiftCups("disco_2", ""));
  for (const name of ["Disco 10", "Disco 20", "Bậu", "La Cà"]) assert.equal(showsGiftCups("store", name), false);
});

test("gift cups count quantities on valid bills without changing total cups", () => {
  const gift = { menuId: "tea", name: "Trà", quantity: 2, lineTotal: 0, note: DISCO_GIFT_NOTE };
  const bill = {
    id: "one", total: 30000, createdAt: timestamp("2026-12-12T12:00:00+07:00"),
    items: [gift, { ...gift, quantity: 1, note: "", giftForMenuId: "tea" },
      { ...gift, lineTotal: 30000 }, { ...gift, note: "" }, { ...gift, menuId: "topping" }],
  };
  const snapshot = buildOverviewSnapshot([bill, { ...bill, id: "void", status: "cancelled" }],
    new Date("2026-12-12T00:00:00+07:00"), new Date("2026-12-12T23:59:59+07:00"), new Set(), new Set(["tea"]));
  assert.equal(snapshot.giftCupCount, 3);
  assert.equal(snapshot.cupCount, 7);
  assert.equal(snapshot.totalRevenue, 30000);
});

test("Disco 1 counts uncategorized drinks on completed bills across overview and shift reports", () => {
  const products = [
    { product_code: "OL", product_name: "Olong Sữa Quế Hoa" },
    { product_code: "TRA", product_name: "Trà Xoài Hồng Bì" },
    { product_code: "TOP", product_name: "Topping Thạch Dừa" },
    { product_code: "MIX", product_name: "Món theo mùa", unit: "Ly" },
    { product_code: "OFF", product_name: "Lục Trà", category: "excluded" },
  ].map(product => ({ ...product, price: 35000, cost: null, has_cost: false }));
  const categories = [{ id: "excluded", name: "Khác", isCupCountConfigured: true, countsAsCup: false }];
  const codes = getCupProductCodes(products, categories, true);
  assert.deepEqual([...codes], ["OL", "TRA", "MIX"]);
  assert.equal(getCupProductCodes(products, categories, false).size, 0);
  const bill = {
    id: "completed", status: "completed" as const, total: 105000,
    createdAt: timestamp("2026-12-04T12:00:00+07:00"),
    items: products.map(product => ({
      menuId: product.product_code, name: product.product_name, quantity: 1, lineTotal: 35000,
      countsAsCup: product.product_code === "MIX" ? false : null,
    })),
  };
  const bills = [bill, { ...bill, id: "void", status: "cancelled" as const }];
  const snapshot = buildOverviewSnapshot(bills, new Date("2026-12-04T00:00:00+07:00"),
    new Date("2026-12-04T23:59:59+07:00"), new Set(), codes);
  assert.equal(snapshot.cupCount, 2);
  assert.equal(countCupsForOverview(bills, codes), 2);
});

test("Disco 1 uses the enabled drink category for historical exclusions", () => {
  const categories = [
    { id: "tea", name: "Trà", isCupCountConfigured: true, countsAsCup: true },
    { id: "topping", name: "Topping", isCupCountConfigured: true, countsAsCup: false },
  ];
  const products = [
    { product_code: "TEA", product_name: "Olong Sữa Quế Hoa", category: "tea" },
    { product_code: "TOP", product_name: "Topping Thạch Dừa", category: "topping" },
  ].map(product => ({ ...product, price: 35000, cost: null, has_cost: false }));
  const completed = {
    id: "old-bill", status: "completed" as const, total: 385000,
    createdAt: timestamp("2026-12-04T10:00:00+07:00"),
    items: [
      { menuId: "TEA", name: "Olong Sữa Quế Hoa", quantity: 11, lineTotal: 385000, countsAsCup: false },
      { menuId: "TOP", name: "Topping Thạch Dừa", quantity: 5, lineTotal: 0, countsAsCup: false },
    ],
  };
  const bills = [completed, { ...completed, id: "cancelled", status: "cancelled" as const }];
  const codes = getCupProductCodes(products, categories, true);
  const snapshot = buildOverviewSnapshot(bills, new Date("2026-12-04T00:00:00+07:00"),
    new Date("2026-12-04T23:59:59+07:00"), new Set(), codes);
  assert.equal(snapshot.cupCount, 11);
  assert.equal(snapshot.totalRevenue, 385000);
  assert.equal(countCupsForOverview(bills, codes), 11);
  assert.equal(countCupsForOverview(bills, getCupProductCodes(products, categories, false)), 0);
});

test('business day includes overnight bills and excludes bills from previous shifts', () => {
  const dates = new Map([['night', '2026-11-30'], ['previous', '2026-11-29']]);
  const bills = [
    { id: 'before-midnight', shiftId: 'night', total: 468000, paymentMethod: 'transfer' as const, createdAt: timestamp('2026-11-30T22:00:00+07:00'), items: [] },
    { id: 'after-midnight', shiftId: 'night', total: 128000, paymentMethod: 'cash' as const, createdAt: timestamp('2026-12-01T01:00:00+07:00'), items: [] },
    { id: 'previous-night', shiftId: 'previous', total: 50000, createdAt: timestamp('2026-11-30T01:00:00+07:00'), items: [] },
    { id: 'cancelled', shiftId: 'night', total: 999000, status: 'cancelled' as const, createdAt: timestamp('2026-12-01T01:30:00+07:00'), items: [] },
  ];
  const snapshot = buildOverviewSnapshot(bills, new Date('2026-11-30T00:00:00+07:00'), new Date('2026-11-30T23:59:59+07:00'), new Set(), new Set(), dates);
  assert.equal(snapshot.totalRevenue, 596000);
  assert.equal(snapshot.orderCount, 2);
  assert.equal(snapshot.cancelledCount, 1);
  assert.deepEqual(snapshot.paymentTotals, { cash: 128000, transfer: 468000 });
  assert.equal(snapshot.salesSeries[0].revenue, 596000);
  assert.equal(snapshot.hourlySeries.find(point => point.key === '01')?.revenue, 128000);
  assert.equal(buildOverviewSnapshot(bills, new Date('2026-12-01T00:00:00+07:00'), new Date('2026-12-01T23:59:59+07:00'), new Set(), new Set(), dates).totalRevenue, 0);
});

test('vouchers follow their shift business date and legacy entries use calendar date', () => {
  const dates = new Map([['night', '2026-11-30'], ['previous', '2026-11-29']]);
  const totals = calculateOverviewVoucherTotals([
    { type: 'income', amount: 20000, shiftId: 'night', happenedAt: timestamp('2026-12-01T01:00:00+07:00') },
    { type: 'income', amount: 50000, shiftId: 'previous', happenedAt: timestamp('2026-11-30T01:00:00+07:00') },
    { type: 'expense', amount: 30000, happenedAt: timestamp('2026-11-30T12:00:00+07:00') },
  ], new Date('2026-11-30T00:00:00+07:00'), new Date('2026-11-30T23:59:59+07:00'), dates);
  assert.deepEqual(totals, { income: 20000, expense: 30000 });
});

test("summarizes completed bills and keeps cancelled bills out of revenue", () => {
  const snapshot = buildOverviewSnapshot(
    [
      {
        id: "bill-1",
        total: 120_000,
        status: "completed",
        createdAt: timestamp("2026-08-17T09:00:00+07:00"),
        items: [
          { menuId: "CF01", name: "Cà phê sữa", quantity: 2, lineTotal: 70_000 },
          { menuId: "TRA01", name: "Trà đào", quantity: 1, lineTotal: 50_000 },
        ],
      },
      {
        id: "bill-2",
        total: 80_000,
        status: "completed",
        createdAt: timestamp("2026-08-18T14:00:00+07:00"),
        items: [{ menuId: "CF01", name: "Cà phê sữa", quantity: 2, lineTotal: 80_000 }],
      },
      {
        id: "bill-3",
        total: 999_000,
        status: "cancelled",
        createdAt: timestamp("2026-08-18T15:00:00+07:00"),
        items: [{ menuId: "CF01", name: "Không tính", quantity: 9, lineTotal: 999_000 }],
      },
    ],
    new Date("2026-08-17T00:00:00+07:00"),
    new Date("2026-08-18T23:59:59+07:00"),
    new Set(["TRA01"]),
    new Set(["CF01", "TRA01"]),
  );

  assert.equal(snapshot.totalRevenue, 200_000);
  assert.equal(snapshot.orderCount, 2);
  assert.equal(snapshot.customerCount, 5);
  assert.equal(snapshot.cupCount, 5);
  assert.equal(snapshot.bakeryCount, 1);
  assert.equal(snapshot.cancelledCount, 1);
  assert.equal(snapshot.averageOrder, 100_000);
  assert.equal(snapshot.itemsSold, 5);
  assert.deepEqual(snapshot.salesSeries.map((point) => point.revenue), [120_000, 80_000]);
  assert.equal(snapshot.hourlySeries.find((point) => point.key === "09")?.revenue, 120_000);
  assert.equal(snapshot.hourlySeries.find((point) => point.key === "14")?.orders, 1);
  assert.deepEqual(snapshot.topProducts[0], {
    name: "Cà phê sữa",
    quantity: 4,
    revenue: 150_000,
  });
});

test("returns a zero-filled daily series when there are no bills", () => {
  const snapshot = buildOverviewSnapshot(
    [],
    new Date("2026-08-15T00:00:00+07:00"),
    new Date("2026-08-17T23:59:59+07:00"),
  );

  assert.equal(snapshot.salesSeries.length, 3);
  assert.deepEqual(snapshot.salesSeries.map((point) => point.revenue), [0, 0, 0]);
  assert.deepEqual(snapshot.topProducts, []);
  assert.equal(snapshot.customerCount, 0);
});

test("aggregates cup-based customer counts by hour and excludes cancelled bills", () => {
  const snapshot = buildOverviewSnapshot(
    [
      {
        id: "bill-hour-1",
        total: 120_000,
        status: "completed",
        createdAt: timestamp("2026-08-18T09:15:00+07:00"),
        items: [{ menuId: "CF01", name: "Cà phê", quantity: 2, lineTotal: 120_000 }],
      },
      {
        id: "bill-hour-2",
        total: 80_000,
        status: "completed",
        createdAt: timestamp("2026-08-18T09:45:00+07:00"),
        items: [{ menuId: "TRA01", name: "Trà", quantity: 1, lineTotal: 80_000 }],
      },
      {
        id: "bill-hour-cancelled",
        total: 999_000,
        status: "cancelled",
        createdAt: timestamp("2026-08-18T09:55:00+07:00"),
        items: [{ menuId: "CF01", name: "Không tính", quantity: 9, lineTotal: 999_000 }],
      },
    ],
    new Date("2026-08-18T00:00:00+07:00"),
    new Date("2026-08-18T23:59:59+07:00"),
    new Set(),
    new Set(["CF01", "TRA01"]),
  );

  const nineAm = snapshot.hourlySeries.find((point) => point.key === "09");
  assert.equal(nineAm?.orders, 2);
  assert.equal(nineAm?.customers, 3);
  assert.equal(snapshot.customerCount, 3);
  assert.equal(snapshot.cupCount, 3);
});

test("percentage change handles a zero comparison period", () => {
  assert.equal(calculatePercentageChange(120, 100), 20);
  assert.equal(calculatePercentageChange(0, 0), 0);
  assert.equal(calculatePercentageChange(120, 0), null);
});

const assertSameDate = (actual: Date, expected: Date) => {
  assert.equal(actual.getTime(), expected.getTime());
};

test("builds current and comparison periods for every overview filter", () => {
  const now = new Date(2026, 7, 18, 11, 26, 0, 0);
  const cases = [
    {
      preset: "today" as const,
      expected: [
        new Date(2026, 7, 18, 0, 0, 0, 0),
        new Date(2026, 7, 18, 23, 59, 59, 999),
        new Date(2026, 7, 17, 0, 0, 0, 0),
        new Date(2026, 7, 17, 23, 59, 59, 999),
      ],
    },
    {
      preset: "yesterday" as const,
      expected: [
        new Date(2026, 7, 17, 0, 0, 0, 0),
        new Date(2026, 7, 17, 23, 59, 59, 999),
        new Date(2026, 7, 16, 0, 0, 0, 0),
        new Date(2026, 7, 16, 23, 59, 59, 999),
      ],
    },
    {
      preset: "last7Days" as const,
      expected: [
        new Date(2026, 7, 12, 0, 0, 0, 0),
        new Date(2026, 7, 18, 23, 59, 59, 999),
        new Date(2026, 7, 5, 0, 0, 0, 0),
        new Date(2026, 7, 11, 23, 59, 59, 999),
      ],
    },
    {
      preset: "thisMonth" as const,
      expected: [
        new Date(2026, 7, 1, 0, 0, 0, 0),
        new Date(2026, 7, 18, 23, 59, 59, 999),
        new Date(2026, 6, 1, 0, 0, 0, 0),
        new Date(2026, 6, 18, 23, 59, 59, 999),
      ],
    },
    {
      preset: "lastMonth" as const,
      expected: [
        new Date(2026, 6, 1, 0, 0, 0, 0),
        new Date(2026, 6, 31, 23, 59, 59, 999),
        new Date(2026, 5, 1, 0, 0, 0, 0),
        new Date(2026, 5, 30, 23, 59, 59, 999),
      ],
    },
  ];

  cases.forEach(({ preset, expected }) => {
    const ranges = getOverviewDateRanges(preset, now);
    assertSameDate(ranges.startDate, expected[0]);
    assertSameDate(ranges.endDate, expected[1]);
    assertSameDate(ranges.previousStartDate, expected[2]);
    assertSameDate(ranges.previousEndDate, expected[3]);
  });
});

test("caps this-month comparison at the final day of a shorter previous month", () => {
  const ranges = getOverviewDateRanges(
    "thisMonth",
    new Date(2026, 2, 31, 9, 0, 0, 0),
  );

  assertSameDate(ranges.previousStartDate, new Date(2026, 1, 1, 0, 0, 0, 0));
  assertSameDate(ranges.previousEndDate, new Date(2026, 1, 28, 23, 59, 59, 999));
});

test("builds a same-length comparison period for a custom range", () => {
  const ranges = getOverviewDateRanges(
    "custom",
    new Date(2026, 7, 31, 9, 0, 0, 0),
    {
      startDate: new Date(2026, 7, 21, 0, 0, 0, 0),
      endDate: new Date(2026, 7, 23, 23, 59, 59, 999),
    },
  );

  assertSameDate(ranges.startDate, new Date(2026, 7, 21, 0, 0, 0, 0));
  assertSameDate(ranges.endDate, new Date(2026, 7, 23, 23, 59, 59, 999));
  assertSameDate(ranges.previousStartDate, new Date(2026, 7, 18, 0, 0, 0, 0));
  assertSameDate(ranges.previousEndDate, new Date(2026, 7, 20, 23, 59, 59, 999));
});

test("calculates cash voucher totals only inside the selected period", () => {
  const totals = calculateOverviewVoucherTotals(
    [
      { type: "income", amount: 50_000, happenedAt: timestamp("2026-08-18T09:00:00+07:00") },
      { type: "expense", amount: 20_000, happenedAt: timestamp("2026-08-18T10:00:00+07:00") },
      { type: "income", amount: 90_000, happenedAt: timestamp("2026-08-17T10:00:00+07:00") },
      { type: "income", amount: 10_000, happenedAt: timestamp("2026-08-18T11:00:00+07:00"), includeInCashFlow: false },
    ],
    new Date("2026-08-18T00:00:00+07:00"),
    new Date("2026-08-18T23:59:59+07:00"),
  );

  assert.deepEqual(totals, { income: 50_000, expense: 20_000 });
});

test("describes the comparison period for each overview preset", () => {
  const previousStart = new Date(2026, 7, 18);
  const previousEnd = new Date(2026, 7, 20);

  assert.equal(getOverviewComparisonLabel("today", previousStart, previousEnd), "hôm qua (18/08/2026)");
  assert.equal(getOverviewComparisonLabel("yesterday", previousStart, previousEnd), "hôm kia (18/08/2026)");
  assert.equal(getOverviewComparisonLabel("thisMonth", previousStart, previousEnd), "tháng trước (cùng số ngày)");
  assert.equal(getOverviewComparisonLabel("custom", previousStart, previousEnd), "18/08/2026 - 20/08/2026");
});

test("returns the ten best-selling products ordered by sold quantity", () => {
  const snapshot = buildOverviewSnapshot(
    [
      {
        id: "bill-top-products",
        total: 780_000,
        status: "completed",
        createdAt: timestamp("2026-08-18T12:00:00+07:00"),
        items: Array.from({ length: 12 }, (_, index) => ({
          name: `Món ${index + 1}`,
          quantity: index + 1,
          lineTotal: (index + 1) * 10_000,
        })),
      },
    ],
    new Date("2026-08-18T00:00:00+07:00"),
    new Date("2026-08-18T23:59:59+07:00"),
  );

  assert.equal(snapshot.topProducts.length, 10);
  assert.equal(snapshot.topProducts[0].name, "Món 12");
  assert.equal(snapshot.topProducts[9].name, "Món 3");
});
