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

const till = await load('src/features/stores/tillReserve.ts');
const daily = await load('src/services/dailyReportService.ts');
{
  const first = { id: '1', shiftType: 'shift_1', status: 'closed', openingCash: 1686000, closingCash: 1372000 };
  const second = { id: '2', shiftType: 'shift_2', shiftNumber: 2, status: 'closed', openingCash: 686000, closingCash: 2480000 };
  const third = { id: '3', shiftType: 'shift_3', shiftNumber: 3, status: 'closed', openingCash: 1000000, closingCash: 1000000 };
  const actual = (shifts, bills = [], vouchers = []) => daily.getDailyTillSummary(
    shifts, bills, vouchers, service.getDailyAdjustedHandover(shifts, bills, vouchers, true)
  );
  assert.deepEqual(actual([first, third]), { amount: null, details: [] });
  const noTopUp = { ...first, shiftType: 'shift_1', openingCash: 990000, closingCash: 990000 };
  const missing = { label: 'Thiếu két đầu ca 1', amount: 10000 };
  assert.deepEqual(daily.getDailyTillSummary([noTopUp], [], [], 0, 'topUpNote'), { details: [], amount: null });
  assert.deepEqual(daily.getDailyTillSummary([noTopUp, second, third], [], [], 1794000, 'topUpNote'), {
    details: [], amount: 1480000, note: '(Bù két ca 2: 314.000đ)',
  });
  assert.deepEqual(actual([noTopUp]), { amount: null, details: [missing] });
  assert.deepEqual(actual([noTopUp, { ...third, closingCash: 1500000 }]), { amount: null, details: [missing] });
  assert.equal(actual([{ ...second, status: 'open' }]).amount, null);
  const expected = { amount: 1480000, details: [
    { label: 'Thiếu két đầu ca 2', amount: 314000 }, { label: 'Bù két ca 2', amount: 314000 }
  ] };
  assert.deepEqual(actual([noTopUp, second]), { amount: 1480000, details: [missing, ...expected.details] });
  assert.deepEqual(actual([second]), expected);
  assert.deepEqual(actual([first, second, third]), expected);
  assert.deepEqual(actual([{ ...second, status: 'open' }], [{ shiftId: '2', total: 1885000 }],
    [{ shiftId: '2', type: 'expense', amount: 91000 }]), expected);
  const partial = { ...second, closingCash: 800000 };
  assert.equal(actual([partial]).amount, 0);
  assert.deepEqual(actual([partial, { ...third, openingCash: 800000, closingCash: 1200000 }]), {
    amount: 200000,
    details: [
      { label: 'Thiếu két đầu ca 2', amount: 314000 }, { label: 'Bù két ca 2', amount: 114000 },
      { label: 'Thiếu két đầu ca 3', amount: 200000 }, { label: 'Bù két ca 3', amount: 200000 },
    ],
  });
}
const requestedShiftTypes = new Set();
globalThis.dailyRequest = async (resource, options, params) => {
  if (resource === 'shifts') {
    requestedShiftTypes.add(params.shiftType);
    return {items: params.shiftType === 'shift_1' ? [{id: 'today'}] : []};
  }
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
  requestedShiftTypes.clear();
  const result = await daily.loadDailyReportData({storeId: 'cafe', startDate, endDate, shiftType});
  assert.deepEqual(requestedShiftTypes, new Set(shiftType === 'all'
    ? ['shift_1', 'shift_2', 'shift_3', 'single'] : [shiftType]));
  assert.deepEqual(result.bills.map(bill => bill.id), ['bills-after-midnight']);
  assert.deepEqual(result.vouchers.map(voucher => voucher.id), ['vouchers-after-midnight']);
}
console.log('PASS daily report excludes previous-day shifts and includes selected shifts beyond midnight');

const lowOpening = [{ status: 'closed', openingCash: 990000, closingCash: 1100000 }];
for (const name of ['Bậu', ' BẬU ', 'Ba\u0323\u0302u']) {
  assert.equal(till.isBauStore(name), true, name);
  assert.equal(daily.showsStandardDailyHandover(name, 'all', lowOpening), true, name);
  assert.equal(daily.showsStandardDailyHandover(name, 'shift_3', lowOpening), false, name);
}
for (const name of ['Bậu 2', 'Disco 1', 'Disco1', 'Cà Go', 'Cà phê', 'Tiệm Lẩu', 'Farm', 'Tiệm bánh', undefined]) {
  assert.equal(till.isBauStore(name), false, name);
  assert.equal(daily.showsStandardDailyHandover(name, 'all', lowOpening), false, name);
}

const storeId = 'store-bau';
const shift = (number, openingCash, closingCash) => ({
  id: `s${number}`, storeId, shiftType: `shift_${number}`, status: 'closed',
  openedAt: { seconds: number * 10 }, openingCash, closingCash,
});
const firstShift = shift(1, 1_000_000, 1_400_000);
const secondShift = shift(2, 1_000_000, 1_409_000);
const finalShift = shift(3, 1_000_000, 1_750_000);
const fullDay = [1, 2, 3].map(n => shift(n, 1_000_000, 1_064_000));
assert.equal(daily.showsStandardDailyHandover('Bậu', 'all', fullDay), false);
assert.equal(daily.showsStandardDailyHandover('Bậu', 'all', []), false);
assert.equal(daily.showsStandardDailyHandover('Bậu', 'all', [firstShift, secondShift, { ...finalShift, closingCash: 888000 }]), true);
assert.equal(daily.showsStandardDailyHandover('Bậu', 'all', [{ ...firstShift, status: 'open', closingCash: null }]), false);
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
