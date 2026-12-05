import { build } from 'esbuild';
import { unlinkSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
import { resolve } from 'node:path';
import assert from 'node:assert/strict';
const outfile = resolve('node_modules/.cache/shift-product-print-test.mjs');
await build({ stdin: { contents: `export { dailyProductReportHtml } from './src/features/stores/dailyProductReport'; export { closedShiftHandoverHtml } from './src/features/stores/closedShiftHandover'; export { takeawayShiftReportHtml } from './src/features/stores/takeawayShiftReport';`, resolveDir: process.cwd(), loader: 'ts' }, outfile, bundle: true, platform: 'node', format: 'esm' });
try {
  const { dailyProductReportHtml, closedShiftHandoverHtml, takeawayShiftReportHtml } = await import(pathToFileURL(outfile));
  const dailyProducts = { date: '2026-12-05', items: [{code:'adult',name:'Vé <người lớn>',quantity:12},{code:'free',name:'Vé miễn phí',quantity:0}] };
  assert.equal(dailyProductReportHtml(undefined), '');
  assert.equal(dailyProductReportHtml({ date:'2026-12-05',items:[] }), '');
  const report = {storeId:'farm',storeName:'Farm',shiftId:'s1',shiftNumber:1,businessDate:'2026-12-05',openedAt:'2026-12-05 08:00:00',closedAt:'2026-12-05 18:00:00',cashierName:'A',openingCash:0,closingCash:100,note:'',summary:{cashSales:100,transferSales:0,totalSales:100,incomeVouchers:0,expenseVouchers:0,expectedClosingCash:100},cycle:null,dailyProducts};
  for (const html of [takeawayShiftReportHtml(report),closedShiftHandoverHtml(report,{drink:0,bakery:0})]) {
    assert.ok(html.includes('Số lượng bán trong ngày'));
    assert.ok(html.includes('05/12/2026'));
    assert.ok(html.includes('Vé &lt;người lớn&gt;'));
    assert.match(html, /Vé miễn phí<\/td><td[^>]*>0<\/td>/);
    assert.match(html, /12<\/td>/);
  }
  console.log('PASS daily product receipt rendering');
} finally { unlinkSync(outfile); }
