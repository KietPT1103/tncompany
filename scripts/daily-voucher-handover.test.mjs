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

for (const name of ['Bậu', ' BẬU ', 'Ba\u0323\u0302u']) {
  assert.equal(daily.showsStandardDailyHandover(name, 'all'), true, name);
  assert.equal(daily.showsStandardDailyHandover(name, 'shift_3'), false, name);
}
for (const name of ['Bậu 2', 'Disco 1', 'Disco1', 'Cà Go', 'Cà phê', 'Tiệm Lẩu', 'Farm', 'Tiệm bánh', undefined]) {
  assert.equal(daily.showsStandardDailyHandover(name, 'all'), false, name);
}

const storeId = 'store-bau';
const shift = (number, openingCash, closingCash) => ({
  id: `s${number}`, storeId, shiftType: `shift_${number}`, status: 'closed',
  openedAt: { seconds: number * 10 }, openingCash, closingCash,
});
const firstShift = shift(1, 1_000_000, 1_400_000);
const secondShift = shift(2, 1_000_000, 1_409_000);
const finalShift = shift(3, 1_000_000, 1_750_000);
const otherStoreShift = { ...finalShift, id: 'other', storeId: 'store-other' };
const calculate = (shifts, vouchers = []) => daily.getStandardDailyHandoverBalance(storeId, shifts, vouchers);
assert.equal(calculate([finalShift, secondShift, otherStoreShift, firstShift]), 1_559_000);
assert.equal(calculate([shift(1, 1_000_000, 1_279_000), shift(2, 1_518_000, 1_239_000), shift(3, 1_000_000, 888_000)]), -112_000);
assert.equal(calculate([shift(1, 888_000, 900_000), shift(3, 1_000_000, 1_100_000)]), 0);
assert.equal(calculate([otherStoreShift]), null);
assert.equal(calculate([firstShift, secondShift]), null);
assert.equal(calculate([firstShift, finalShift, { ...secondShift, status: 'open' }]), null);
assert.equal(calculate([firstShift, { ...finalShift, closingCash: null }]), null);
assert.equal(calculate([
  { ...firstShift, businessCycleId: 'cycle', isFinalShift: false },
  { ...secondShift, businessCycleId: 'cycle', isFinalShift: true },
]), 809_000);
const transfer = { type: 'income', sourceShiftId: firstShift.id, shiftId: finalShift.id, amount: 200_000 };
assert.equal(calculate([firstShift, secondShift, finalShift], [transfer]), 1_359_000);
assert.equal(calculate([firstShift, secondShift, finalShift], [{ ...transfer, isCancelled: true }]), 1_559_000);
console.log('PASS standard daily handover counts every closed shift and keeps one till reserve');
