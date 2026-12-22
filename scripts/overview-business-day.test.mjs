import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { resolve } from 'node:path';

const bundled = await build({
  stdin: { contents: `export {buildReportShiftRows} from './src/services/overviewShiftService'; export {loadOverviewReportData} from './src/services/overviewReportService'; export {buildOverviewSnapshot,calculateOverviewVoucherTotals} from './src/app/(dashboard)/overview/overviewData';`, resolveDir: process.cwd(), loader: 'ts' },
  bundle: true, write: false, format: 'esm', platform: 'node', alias: { '@': resolve('src') }, define: { 'import.meta.env': '{}' },
  plugins: [{ name: 'api-fixture', setup(builder) {
    builder.onResolve({ filter: /(?:services\/posApi|\.\/posApi)$/ }, () => ({ path: 'api', namespace: 'fixture' }));
    builder.onLoad({ filter: /.*/, namespace: 'fixture' }, () => ({ contents: 'export const posRequest=(...args)=>globalThis.overviewRequest(...args);', loader: 'js' }));
  } }],
});
const service = await import('data:text/javascript;base64,' + Buffer.from(bundled.outputFiles[0].text).toString('base64'));
const timestamp = date => ({ seconds: new Date(date).getTime() / 1000 });
const bills = [
  { id: 'before', shiftId: 'night', total: 468000, createdAt: timestamp('2026-11-30T23:00:00+07:00'), items: [] },
  { id: 'after', shiftId: 'night', total: 128000, createdAt: timestamp('2026-12-01T01:00:00+07:00'), items: [] },
  { id: 'previous', shiftId: 'previous', total: 50000, createdAt: timestamp('2026-11-30T01:00:00+07:00'), items: [] },
];
let keepLegacy = false;
globalThis.overviewRequest = async (resource, options, params) => {
  if (resource === 'shifts') return { items: params.shiftType === 'shift_2' ? [
    { id: 'night', businessDate: '2026-11-30' },
    { id: 'previous', openedAt: timestamp('2026-11-29T20:00:00+07:00') },
  ] : [] };
  if (params.shiftIds) {
    assert.equal(params.startDate, undefined, 'Shift reads must include bills after midnight');
    assert.equal(params.endDate, undefined);
    assert.equal(params.shiftIds, 'night,previous');
    return { items: resource === 'bills' ? bills : [{ id: 'voucher', shiftId: 'night', type: 'income', amount: 20000, happenedAt: timestamp('2026-12-01T01:10:00+07:00') }] };
  }
  return { items: resource === 'bills' ? [bills[0], bills[2], ...(keepLegacy ? [{ id: 'legacy', total: 7000, createdAt: timestamp('2026-11-30T12:00:00+07:00'), items: [] }] : [])] : [] };
};
const options = { storeId: 'cafe', startDate: new Date('2026-11-29T00:00:00+07:00'), endDate: new Date('2026-11-30T23:59:59+07:00') };
const currentStart = new Date('2026-11-30T00:00:00+07:00');
const report = await service.loadOverviewReportData(options);
assert.equal(report.bills.length, 3, 'Calendar and shift reads never double-count assigned bills');
assert.equal(service.buildOverviewSnapshot(report.bills, currentStart, options.endDate, new Set(), new Set(), report.businessDates).totalRevenue, 596000);
assert.equal(service.buildOverviewSnapshot(report.bills, options.startDate, new Date('2026-11-29T23:59:59+07:00'), new Set(), new Set(), report.businessDates).totalRevenue, 50000);
assert.deepEqual(service.calculateOverviewVoucherTotals(report.vouchers, currentStart, options.endDate, report.businessDates), { income: 20000, expense: 0 });
keepLegacy = true;
const legacy = await service.loadOverviewReportData(options);
assert.equal(service.buildOverviewSnapshot(legacy.bills, currentStart, options.endDate, new Set(), new Set(), legacy.businessDates).totalRevenue, 603000, 'Legacy bills without shifts remain visible');
const manyBills = Array.from({ length: 2001 }, (_, index) => ({ ...bills[1], id: `bill-${index}`, total: 1000 }));
const offsets = [];
globalThis.overviewRequest = async (resource, options, params) => {
  if (resource === 'shifts') return { items: params.shiftType === 'shift_2' ? [{ id: 'night', businessDate: '2026-11-30' }] : [] };
  if (resource !== 'bills' || !params.shiftIds) return { items: [] };
  offsets.push(params.offset);
  return { items: manyBills.slice(params.offset, params.offset + params.limit) };
};
const paged = await service.loadOverviewReportData(options);
assert.deepEqual(offsets, [0, 2000], 'Overview loader fetches every page of shift bills');
assert.equal(service.buildOverviewSnapshot(paged.bills, currentStart, options.endDate, new Set(), new Set(), paged.businessDates).totalRevenue, 2001000);
console.log('PASS overview business day: 596000 including after midnight, previous period, vouchers, openedAt fallback, legacy entries and pagination');

// 30 days plus the preceding 30, with three shifts per day.
const shifts = Array.from({ length: 180 }, (_, i) => ({
  id: 'shift-' + i, shiftType: 'shift_' + (i % 3 + 1), openingCash: 0,
  businessDate: new Date(Date.UTC(2026, 9, 2 + Math.floor(i / 3))).toISOString().slice(0, 10),
  openedAt: { seconds: Date.UTC(2026, 9, 2 + Math.floor(i / 3)) / 1000 },
}));
let calls = 0;
globalThis.overviewRequest = async (resource, _, params) => {
  calls++;
  if (resource === 'shifts') return { items: shifts.filter(s => s.shiftType === params.shiftType) };
  if (!params.shiftIds) {
    assert.equal(params.unassignedOnly, 1);
    return { items: [] };
  }
  const ids = params.shiftIds.split(',');
  assert.ok(ids.length <= 50);
  return { items: ids.map(shiftId => resource === 'bills'
    ? { id: 'b' + shiftId, shiftId, total: 100, items: [], status: 'completed' }
    : { id: 'v' + shiftId, shiftId, type: 'income', amount: 20 }) };
};
const month = await service.loadOverviewReportData({ ...options, startDate: new Date('2026-10-02T00:00:00+07:00') });
assert.equal(month.bills.length, 180);
const rows = service.buildReportShiftRows({ ...month, shifts: month.shifts.filter(s => s.businessDate >= '2026-11-01') });
assert.equal(rows.length, 90);
assert.ok(rows.every(row => row.summary.totalSales === 100 && row.summary.incomeVouchers === 20));
assert.equal(calls, 14);
console.log('PASS 30 days + comparison: 14 POS requests including shift summaries');
