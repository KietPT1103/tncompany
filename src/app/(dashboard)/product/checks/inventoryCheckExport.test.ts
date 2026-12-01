import assert from 'node:assert/strict';
import test from 'node:test';
import ExcelJS from 'exceljs';
import { buildInventoryCheckWorkbook } from './inventoryCheckExport.ts';

const report={code:'KK20261130-001',store:'cafe',date:'2026-11-30',status:'draft' as const,createdAt:'2026-11-30 22:26:13',createdBy:'Admin',completedAt:null,completedBy:'',note:'Kiểm cuối ngày',unsaved:false};
const lines=[
  {code:'NL01',name:'Sữa',unit:'kg',factor:1000,system:12500,actual:10000,resolution:'adjustment',note:'Thiếu 2,5 kg'},
  {code:'NL02',name:'Cacao',unit:'túi',factor:1,system:3,actual:null,resolution:'missing_receipt',note:'Chờ bổ sung'},
  {code:'NL03',name:'Trà',unit:'g',factor:1,system:2,actual:0,resolution:'adjustment',note:'Đã hết'},
];
test('export preserves check date, metadata and purchase units without treating uncounted as zero',()=>{
 const book=buildInventoryCheckWorkbook(report,lines);const sheet=book.worksheets[0];
 assert.equal(book.worksheets.length,1);
 assert.match(String(sheet.getCell('A2').value),/KK20261130-001.*2026-11-30/);
 assert.match(String(sheet.getCell('A3').value),/Nháp/);
 assert.equal(sheet.getCell('E10').value,12.5);assert.equal(sheet.getCell('F10').value,10);
 assert.deepEqual(sheet.getCell('G10').value,{formula:'ROUND(F10-E10,6)',result:-2.5});
 assert.equal(sheet.getCell('F11').value,null);assert.equal(sheet.getCell('G11').value,null);
 assert.equal(sheet.getCell('H11').value,'Chưa kiểm');assert.equal(sheet.getCell('I11').value,'Thiếu phiếu nhập — chờ bổ sung');
 assert.equal(sheet.getCell('F12').value,0);assert.equal(sheet.getCell('J12').value,'Đã hết');
 assert.match(String(sheet.getCell('A8').value),/2\/3/);
});
test('roundtrip includes all rows, text stays text, completed and unsaved labels are explicit',async()=>{
 const rows=Array.from({length:40},(_,i)=>({...lines[0],code:'000'+i,note:i===0?'=SUM(A1:A2)':'Long explanation'}));
 const book=buildInventoryCheckWorkbook({...report,status:'completed',completedAt:'2026-12-02 10:00:00',completedBy:'Manager'},rows);
 const bytes=await book.xlsx.writeBuffer();const loaded=new ExcelJS.Workbook();await loaded.xlsx.load(bytes);const sheet=loaded.worksheets[0];
 assert.equal(sheet.getCell('B49').value,'00039');assert.equal(sheet.getCell('J10').value,'=SUM(A1:A2)');
 assert.equal(sheet.getCell('G10').result,-2.5);assert.match(String(sheet.getCell('A5').value),/2026-12-02/);
 assert.match(String(buildInventoryCheckWorkbook({...report,unsaved:true},lines).worksheets[0].getCell('A3').value),/chưa lưu/i);
});
