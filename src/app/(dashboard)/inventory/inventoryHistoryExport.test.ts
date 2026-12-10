import assert from 'node:assert/strict';
import test from 'node:test';
import ExcelJS from 'exceljs';
import { buildInventoryHistoryWorkbook } from './inventoryHistoryExport.ts';

test('exports every filtered row beyond one page with numeric amounts and filter context', async () => {
  const rows = Array.from({length:35}, (_, id) => ({
    entry: {id:String(id),type:'receipt' as const,code:'NK'+id,date:'2026-11-30',createdAt:'2026-11-30 21:30:27',status:'completed' as const,actorName:'Nhi',counterpart:'NCC',note:'Phiếu',totalAmount:500,totalQuantity:2.5,items:[]},
    item: {id,ingredientCode:'NL'+id,ingredientName:'Cà phê',quantity:2.5,unit:'kg',unitCost:200,lineTotal:500,note:'',stockBefore:0,stockAfter:2.5},
  }));
  const source = buildInventoryHistoryWorkbook(rows, {storeId:'cafe',dateFrom:'2026-11-01',dateTo:'2026-11-30',type:'receipt',query:'cà phê'});
  const book = new ExcelJS.Workbook();
  await book.xlsx.load(await source.xlsx.writeBuffer());
  const sheet = book.worksheets[0];
  assert.match(String(sheet.getCell('A2').value), /2026-11-01.*2026-11-30/);
  assert.match(String(sheet.getCell('A3').value), /Nhập kho.*cà phê/);
  assert.equal(sheet.getCell('D41').value, 'NL34');
  assert.equal(sheet.getCell('F7').value, 2.5);
  assert.equal(sheet.getCell('K7').value, 500);
  assert.equal(sheet.getCell('N7').value, 'Hoàn thành');
  assert.equal(sheet.getCell('O7').value, 'Phiếu');
});

test('issue prices and unknown stock remain empty rather than invented zeros', () => {
  const entry = {id:'1',type:'issue' as const,code:'XK1',date:'2026-11-30',createdAt:'',status:'draft' as const,actorName:'Nhi',counterpart:'Quầy',note:'',totalAmount:0,totalQuantity:2,items:[]};
  const item = {id:1,ingredientCode:'NL1',ingredientName:'Đào',quantity:2,unit:'lon',unitCost:0,lineTotal:0,note:''};
  const sheet = buildInventoryHistoryWorkbook([{entry,item}], {storeId:'cafe',dateFrom:'2026-11-01',dateTo:'2026-11-30',type:'all',query:''}).worksheets[0];
  for (const cell of ['G7','H7','J7','K7']) assert.equal(sheet.getCell(cell).value, null);
});
