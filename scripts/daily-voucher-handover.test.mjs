import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { resolve } from 'node:path';

async function load(entry) {
  const result = await build({entryPoints: [entry], bundle: true, write: false, format: 'esm', platform: 'node',
    alias: {'@': resolve('src')}, define: {'import.meta.env': '{}'},
    plugins: [{name: 'api-fixture', setup(builder) {
      builder.onResolve({filter: /(?:services\/posApi|\.\/posApi)$/}, () => ({path: 'api', namespace: 'fixture'}));
      builder.onLoad({filter: /.*/, namespace: 'fixture'}, () => ({contents: 'export const posRequest=(...args)=>globalThis.dailyRequest(...args);', loader: 'js'}));
    }}]});
  return import('data:text/javascript;base64,' + Buffer.from(result.outputFiles[0].text).toString('base64'));
}
const service = await load('src/services/shiftService.ts');
const negative = {id: 'negative', status: 'closed', openingCash: 100000, closingCash: 0};
const positive = {id: 'positive', status: 'closed', openingCash: 0, closingCash: 300000};
const summary = service.summarizeBillsForShift([], 100000, [{type: 'expense', amount: 150000}]);
assert.equal(summary.expectedClosingCash, -50000, 'Reconciliation retains the actual deficit');
assert.equal(service.getShiftHandoverAmount(summary), 0);
assert.equal(service.getDailyAdjustedHandover([negative, positive], [], []), 300000, 'Negative shift cannot reduce another shift handover');
const overview = await load('src/services/overviewShiftService.ts');
const startDate = new Date('2026-11-30T00:00:00+07:00');
const endDate = new Date('2026-11-30T23:59:59+07:00');
let voucherCalls = 0;
globalThis.dailyRequest = async (resource, options, params) => {
  if (resource === 'shifts') return {items: params.shiftType === 'shift_1' ? [{id: 'overnight', openingCash: 0}] : []};
  if (resource === 'vouchers') {
    voucherCalls++;
    assert.equal(params.startDate, undefined);
    assert.equal(params.endDate, undefined);
  }
  return {items: []};
};
await overview.loadOverviewShiftRevenue({storeId: 'cafe', startDate, endDate});
assert.equal(voucherCalls, 1);
console.log('PASS vouchers follow shifts and nonnegative per-shift handover');

const daily = await load('src/services/dailyReportService.ts');
globalThis.dailyRequest = async (resource, options, params) => {
  if (resource === 'shifts') return {items: params.shiftType === 'shift_1' ? [{id: 'today'}] : []};
  if (params.shiftIds) {
    assert.equal(params.shiftIds, 'today');
    assert.equal(params.startDate, undefined, 'Include the selected shift past midnight');
    assert.equal(params.endDate, undefined);
    return {items: [
      {id: resource + '-after-midnight', shiftId: 'today'},
      {id: resource + '-previous-shift', shiftId: 'yesterday'},
      {id: resource + '-unassigned'},
    ]};
  }
  return {items: [
    {id: resource + '-previous-shift', shiftId: 'yesterday'},
    {id: resource + '-unassigned'},
  ]};
};
for (const shiftType of ['all', 'shift_1']) {
  const result = await daily.loadDailyReportData({storeId: 'cafe', startDate, endDate, shiftType});
  assert.deepEqual(result.bills.map(bill => bill.id), ['bills-after-midnight']);
  assert.deepEqual(result.vouchers.map(voucher => voucher.id), ['vouchers-after-midnight']);
}
console.log('PASS daily report excludes previous-day shifts and includes selected shifts beyond midnight');

for (const name of ['Bậu', 'Disco 1', 'Disco1', 'Cà Go', 'CÀ GO']) {
  assert.equal(daily.showsStandardDailyHandover(name, 'all'), true, name);
  assert.equal(daily.showsStandardDailyHandover(name, 'shift_3'), false, name);
}
for (const name of ['Disco 2', 'Disco 10', 'Cà Go 2', 'Cà phê', 'Tiệm Lẩu', 'Farm', 'Tiệm bánh', undefined]) {
  assert.equal(daily.showsStandardDailyHandover(name, 'all'), false, name);
}

const storeId = 'store-bau';
const finalShift = { storeId, shiftType: 'shift_3', status: 'closed', closingCash: 888_000 };
const earlierShift = { storeId, shiftType: 'shift_1', status: 'closed', closingCash: 1_279_000 };
const otherStoreShift = { ...finalShift, storeId: 'store-disco', closingCash: 1_900_000, openedAt: { seconds: 30 } };
assert.equal(daily.getFinalTillBalance(storeId, [earlierShift, finalShift, otherStoreShift]), -112_000);
assert.equal(daily.getFinalTillBalance(storeId, [otherStoreShift]), null);
assert.equal(daily.getFinalTillBalance(storeId, [{ ...finalShift, closingCash: 0 }]), -1_000_000);
assert.equal(daily.getFinalTillBalance(storeId, [{ ...finalShift, closingCash: 1_000_000 }]), 0);
assert.equal(daily.getFinalTillBalance(storeId, [{ ...finalShift, closingCash: 1_655_000 }]), 655_000);
assert.equal(daily.getFinalTillBalance(storeId, [earlierShift]), null);
assert.equal(daily.getFinalTillBalance(storeId, [{ ...finalShift, closingCash: null }]), null);
assert.equal(daily.getFinalTillBalance(storeId, [
  { ...finalShift, openedAt: { seconds: 20 }, status: 'open' },
  { ...finalShift, openedAt: { seconds: 10 }, closingCash: 1_655_000 },
]), null, 'A reopened final shift must be closed again');
assert.equal(daily.getFinalTillBalance(storeId, [
  { ...finalShift, businessCycleId: 'cycle', isFinalShift: false },
  { ...earlierShift, shiftType: 'shift_2', businessCycleId: 'cycle', isFinalShift: true },
]), 279_000);
console.log('PASS final till balance includes shortages and surpluses against the reserve');
