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
assert.equal(service.getDailyAdjustedHandover([negative, positive], [], [], true, true), 200000, 'Disco daily total nets a short shift against others');
assert.equal(service.getDailyAdjustedHandover([{...negative, status: 'open'}], [], [{shiftId: 'negative', type: 'expense', amount: 50000}], true, true), -50000);
assert.equal(service.getAdjustedShiftHandover(negative, [], []), 0, 'Per-shift handover stays nonnegative');
const overview = await load('src/services/overviewShiftService.ts');
const startDate = new Date('2026-11-30T00:00:00+07:00');
const endDate = new Date('2026-11-30T23:59:59+07:00');
let voucherCalls = 0;
globalThis.dailyRequest = async (resource, options, params) => {
  if (resource === 'shifts') return {items: params.shiftType === 'all' ? [{id: 'overnight', openingCash: 0, shiftType: 'shift_1'}] : []};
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
const discoShifts = [[1000000,1070000],[1000000,795000],[795000,885000]].map(([openingCash,closingCash],i) =>
  ({id:String(i),openedAt:{seconds:i+1},openingCash,closingCash,status:'closed'})).reverse();
const net = service.getDailyAdjustedHandover(discoShifts, [], [], true, true);
assert.deepEqual(till.dailyReserveBalance('cart','Disco 2',discoShifts,net),{opening:1000000,handover:-45000,carry:955000});
assert.equal(till.dailyReserveBalance('cart','Disco 2',[{openingCash:937000}],420000).handover,357000);
assert.equal(till.dailyReserveBalance('cart','Lóc Cóc',discoShifts,net),undefined);
const { takeawayShiftReportHtml } = await load('src/features/stores/takeawayShiftReport.ts');
assert.deepEqual(till.dailyReserveBalance('cart','La Cà',[{openingCash:250000}],70000),{opening:250000,handover:20000,carry:300000});
assert.equal(till.getTillReserve('cart','La Cà 2'),undefined);
for (const [storeName, reserve] of Object.entries({'Disco 1':1000000,'Disco 2':1000000,'Bậu':1000000,'Cà Go':500000,'La Cà':300000})) {
  const balance = till.dailyReserveBalance('cart',storeName,[{openingCash:reserve}],net);
  assert.deepEqual(balance,{opening:reserve,handover:-45000,carry:reserve-45000});
  const slip = takeawayShiftReportHtml({
    storeId:'cart',storeName,businessDate:'2026-12-30',shiftId:'last',shiftNumber:3,isFinalShift:true,
    cashierName:'Test',openedAt:'17:59',closedAt:'22:39',openingCash:795000,closingCash:885000,
    summary:{totalSales:478000,cashSales:195000,transferSales:283000,incomeVouchers:0,expenseVouchers:105000,expectedClosingCash:885000},
    cycle:{shifts:[],totalSales:1558000,cashSales:700000,transferSales:858000,incomeVouchers:0,expenseVouchers:765000,
      dailyOpeningCash:reserve,dailyReserve:reserve,expectedHandover:-65000,difference:20000,actualHandover:-45000}
  });
  assert.match(slip,/Bàn giao thực tế<\/td><td>-45\.000 đ/);
  assert.ok(slip.includes(`Tiền mở ca 1 (31/12/2026)</td><td>${balance.carry.toLocaleString('vi-VN')} đ`),storeName);
}
assert.equal(till.nextOpeningLabel('2026-12-31'), 'Tiền mở ca 1 (01/01/2027)');
assert.equal(till.nextOpeningLabel('2028-02-28'), 'Tiền mở ca 1 (29/02/2028)');
const daily = await load('src/services/dailyReportService.ts');
{
  // Reproduce the 22/12 totals with a short shift and two till top-ups.
  const shifts = [[770000, 1051000], [730000, 688000], [823000, 1000000]].map(([openingCash, closingCash], i) => ({
    id: String(i + 1), shiftNumber: i + 1, openingCash, closingCash, status: 'closed',
  }));
  const bills = [245000, 78000, 177000].map((total, i) => ({
    shiftId: String(i + 1), total, paymentMethod: 'cash', status: 'completed',
  }));
  const vouchers = [{ shiftId: '2', type: 'expense', amount: 120000 }];
  const gross = service.getDailyAdjustedHandover(shifts, bills, vouchers, true);
  assert.equal(gross, 458000);
  for (const name of ['Bậu', 'Disco 1', 'Disco 2']) {
    const net = till.shouldNetDailyShifts('cart', name);
    assert.deepEqual(service.reconcileDailyCash(shifts, bills, vouchers, net), { expectedHandover: 380000, difference: 36000 });
    assert.equal(service.getDailyAdjustedHandover(shifts, bills, vouchers, true, net), 416000, name);
    assert.equal(service.getDailyAdjustedHandover([shifts[1]], [], [], false, net), -42000, name);
    const reserve = till.getTillReserve('cart', name);
    assert.equal(daily.getDailyTillSummary(shifts, bills, vouchers, gross, reserve).amount, 51000, name);
  }
  for (const name of ['Bậu 2', 'Xôi xéo', 'Lóc Cóc', 'Disco 20', undefined]) {
    const net = till.shouldNetDailyShifts('cart', name);
    assert.equal(service.getDailyAdjustedHandover(shifts, bills, vouchers, true, net), 458000, name);
    assert.equal(service.getDailyAdjustedHandover([shifts[1]], [], [], false, net), 0, name);
  }
}
{
  // Bậu 18/12: the last till was counted 10,000 below the expected balance.
  const shifts = [1069000, 1053000, 1225000].map((closingCash, i) => ({
    id: String(i + 1), openingCash: 1000000, closingCash, status: 'closed',
  }));
  const bills = [114000, 168000, 486000].map((total, i) => ({
    shiftId: String(i + 1), total, status: 'completed', paymentMethod: 'cash',
  }));
  bills.push({shiftId: '3', total: 261000, status: 'completed', paymentMethod: 'transfer'});
  const expenses = [['1',45000], ['2',90000], ['2',25000], ['3',251000]]
    .map(([shiftId, amount]) => ({shiftId, amount, type: 'expense'}));
  const reconcile = (rows, name = 'Bậu') => service.reconcileDailyCash(rows, bills, expenses, till.shouldNetDailyShifts('cart', name));
  assert.deepEqual(reconcile(shifts), {expectedHandover: 357000, difference: -10000});
  assert.equal(service.getDailyAdjustedHandover(shifts, bills, expenses, true), 347000);
  assert.deepEqual(reconcile([shifts[2]]), {expectedHandover: 235000, difference: -10000});
  assert.equal(reconcile(shifts, 'Bậu 2').difference, 0);
  assert.equal(reconcile([{...shifts[2], status: 'open', closingCash: null}]).difference, 0);
  assert.equal(reconcile([{...shifts[0], closingCash: 1072000}, shifts[2]]).difference, -7000);
}
{
  const shifts = [
    {id: '1', shiftType: 'shift_1', status: 'closed', openingCash: 1000000, closingCash: 925000},
    {id: '2', shiftType: 'shift_2', status: 'closed', openingCash: 909000, closingCash: 1359000},
    {id: '3', shiftType: 'shift_3', status: 'closed', openingCash: 1000000, closingCash: 2065000},
  ];
  const total = service.getDailyAdjustedHandover(shifts, [], [], true);
  assert.equal(total, 1515000);
  assert.equal(daily.getDailyTillSummary(shifts, [], [], total, 1000000).amount, 1424000);
  const shortShift = shifts[0];
  const options = {showClosingShortage: true};
  assert.deepEqual(daily.getDailyTillSummary([shortShift], [], [], 0, 1000000, options), {
    amount: 0,
    notes: ['(thiếu két 75.000 đ)'],
  });
  assert.equal(daily.getDailyTillSummary([shortShift], [], [], 0, 1000000), undefined);
  assert.equal(daily.getDailyTillSummary([{...shortShift, status: 'open'}], [], [], 0, 1000000, options), undefined);
  assert.equal(daily.getDailyTillSummary([{...shortShift, closingCash: 1000000}], [], [], 0, 1000000, options), undefined);
}
{
  const first = { id: '1', shiftType: 'shift_1', status: 'closed', openingCash: 1686000, closingCash: 1372000 };
  const second = { id: '2', shiftType: 'shift_2', shiftNumber: 2, status: 'closed', openingCash: 686000, closingCash: 2480000 };
  const third = { id: '3', shiftType: 'shift_3', shiftNumber: 3, status: 'closed', openingCash: 1000000, closingCash: 1000000 };
  const actual = (shifts, bills = [], vouchers = []) => daily.getDailyTillSummary(
    shifts, bills, vouchers, service.getDailyAdjustedHandover(shifts, bills, vouchers, true), till.STANDARD_TILL_RESERVE
  );
  assert.equal(actual([first, third]), undefined);
  const noTopUp = { ...first, openingCash: 990000, closingCash: 990000 };
  assert.equal(actual([noTopUp]), undefined);
  assert.equal(actual([noTopUp, { ...third, closingCash: 1500000 }]), undefined);
  assert.equal(actual([{ ...second, status: 'open' }]), undefined);
  const expected = { amount: 1480000, notes: ['(Bù két ca 2: 314.000đ)'] };
  assert.deepEqual(actual([noTopUp, second]), expected);
  assert.deepEqual(actual([second]), expected);
  assert.deepEqual(actual([first, second, third]), expected);
  assert.deepEqual(actual([{ ...second, status: 'open' }], [{ shiftId: '2', total: 1885000 }],
    [{ shiftId: '2', type: 'expense', amount: 91000 }]), expected);
  const partial = { ...second, closingCash: 800000 };
  assert.equal(actual([partial]).amount, 0);
  assert.deepEqual(actual([partial, { ...third, openingCash: 800000, closingCash: 1200000 }]), {
    amount: 200000,
    notes: ['(Bù két ca 2: 114.000đ)', '(Bù két ca 3: 200.000đ)'],
  });
}
{
  // Disco 1 21/12: shift 2 leaves the till 378,000 short and shift 3 tops it up.
  const shifts = [[1000000, 1000000], [1000000, 622000], [622000, 1502000]].map(([openingCash, closingCash], i) => ({
    id: String(i + 1), shiftType: `shift_${i + 1}`, status: 'closed', openingCash, closingCash,
  }));
  const net = service.getDailyAdjustedHandover(shifts, [], [], true, true);
  const gross = service.getDailyAdjustedHandover(shifts, [], [], true);
  assert.equal(net, 502000);
  assert.deepEqual(daily.getDailyTillSummary(shifts, [], [], gross, 1000000), {
    amount: 502000, notes: ['(Bù két ca 3: 378.000đ)'],
  }, 'Top-up is deducted once from the gross handover');
  const { readFileSync } = await import('node:fs');
  assert.match(readFileSync('src/app/(dashboard)/pos/page.tsx', 'utf8'),
    /getDailyTillSummary\([^)]*dailyGrossHandover/, 'Report passes the gross, not net, total');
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

for (const name of ['Bậu', ' BẬU ', 'Bậu'.normalize('NFD'), 'Disco 1', 'Disco1', 'Disco 2', 'Disco2', ' CÀ GO ', 'Cà Go'.normalize('NFD'), 'Quầy Cago']) {
  assert.equal(till.tracksTillReserve('cart', name), true, name);
}
for (const name of ['Bậu 2', 'Disco 10', 'Cà Go 2', 'Cà phê', 'Tiệm Lẩu', 'Farm', undefined]) {
  assert.equal(till.tracksTillReserve('cart', name), false, name);
}
const bau = [
  { id: 'a', shiftType: 'shift_1', openingCash: 1000000, closingCash: 1000000, status: 'closed' },
  { id: 'b', shiftType: 'shift_2', openingCash: 874000, closingCash: 973000, status: 'closed' },
  { id: 'c', shiftType: 'shift_3', openingCash: 973000, closingCash: 1015000, status: 'closed' },
];
const total = service.getDailyAdjustedHandover(bau, [], [], true);
assert.equal(total, 141000);
const bauSummary = daily.getDailyTillSummary(bau, [], [], total, till.getTillReserve('cart', 'Bậu'));
assert.deepEqual(bauSummary, { amount: 15000, notes: ['(Bù két ca 2: 99.000đ)', '(Bù két ca 3: 27.000đ)'] });
assert.equal(till.tillRowsHtml(undefined), '');
assert.equal(till.tillRowsHtml(bauSummary).match(/<tr/g).length, 3);
const transfer = { type: 'income', sourceShiftId: 'c', shiftId: 'a', amount: 5000 };
assert.equal(daily.getDailyTillSummary(bau, [], [transfer], service.getDailyAdjustedHandover(bau, [], [transfer], true), till.getTillReserve('cart', 'Bậu')).amount, 10000);
const caGoReserve = till.getTillReserve('cart', 'Cà Go');
assert.equal(caGoReserve, 500000);
assert.equal(till.getTillReserve('cart', 'Disco 1'), 1000000);
assert.equal(till.getTillReserve('cart', 'Disco 2'), 1000000);
assert.equal(till.getTillReserve('disco_2'), 1000000);
assert.equal(till.getTillReserve('cart', 'Disco 20'), undefined);
assert.equal(till.getTillReserve('disco_1', 'Cà Go'), 1000000);
const caGo = [{id: 'b', shiftType: 'shift_2', openingCash: 386000, closingCash: 800000, status: 'closed'}];
assert.deepEqual(daily.getDailyTillSummary(caGo, [], [], 414000, caGoReserve), {amount: 300000, notes: ['(Bù két ca 2: 114.000đ)']});
assert.equal(daily.getDailyTillSummary(bau, [], [], total, caGoReserve), undefined);
console.log('PASS Bậu, Disco 1 and Cà Go show only actual top-ups, one note per shift');
