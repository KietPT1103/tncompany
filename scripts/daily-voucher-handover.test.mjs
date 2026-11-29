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
    assert.equal(params.startDate, startDate);
    assert.equal(params.endDate, endDate);
  }
  return {items: []};
};
await overview.loadOverviewShiftRevenue({storeId: 'cafe', startDate, endDate});
assert.equal(voucherCalls, 1);
console.log('PASS daily voucher date bounds and nonnegative per-shift handover');
