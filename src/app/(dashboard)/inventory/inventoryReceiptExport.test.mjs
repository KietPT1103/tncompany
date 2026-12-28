import assert from 'node:assert/strict';
import test from 'node:test';
import * as XLSX from 'xlsx';
import { buildReceiptDetailsWorkbook } from './inventoryReceiptExport.ts';

const line = {
  id: 1, productId: '246', productCode: 'NL246', productName: 'Nhãn Lon',
  quantity: 24, unit: 'lon', unitCost: 39000, unitPrice: 39000, lineTotal: 936000, note: '',
};
const receipt = {
  receiptDate: '2026-12-01', receiptCode: 'NK20261201-006', status: 'completed',
  items: [line], note: '',
};

test('Excel preserves receipt dates, numeric values and item notes across multiple lines', () => {
  const second = { ...line, id: 2, productName: 'Bột', quantity: 1.25, unit: 'kg', unitCost: 0, lineTotal: 0, note: 'Tặng' };
  const book = buildReceiptDetailsWorkbook([{ ...receipt, items: [line, second], note: 'Ca chiều' }]);
  const bytes = XLSX.write(book, { type: 'buffer', bookType: 'xlsx' });
  const sheet = XLSX.read(bytes, { cellNF: true }).Sheets['Chi tiết nhập kho'];
  assert.equal(sheet.A2.w, '01/12/2026');
  assert.ok(Number.isInteger(sheet.A2.v));
  assert.deepEqual(XLSX.utils.sheet_to_json(sheet, { header: 1, raw: true }), [
    ['Ngày', 'Mã phiếu', 'Tên món', 'Số lượng', 'Đơn vị', 'Đơn giá', 'Thành tiền', 'Ghi chú'],
    [sheet.A2.v, receipt.receiptCode, 'Nhãn Lon', 24, 'lon', 39000, 936000, 'Ca chiều'],
    [sheet.A2.v, receipt.receiptCode, 'Bột', 1.25, 'kg', 0, 0, 'Tặng'],
  ]);
});

test('skips empty and unposted receipts, retaining every completed line beyond 100 receipts', () => {
  const skipped = [
    { ...receipt, items: [] },
    ...['draft', 'pending_explanation', 'deleted', 'cancelled'].map(status => ({ ...receipt, status })),
  ];
  assert.equal(buildReceiptDetailsWorkbook(skipped), null);
  const receipts = Array.from({ length: 101 }, (_, index) => ({ ...receipt, receiptCode: 'NK-' + index }));
  const sheet = buildReceiptDetailsWorkbook([...skipped, ...receipts]).Sheets['Chi tiết nhập kho'];
  assert.equal(sheet.B2.v, 'NK-0');
  assert.equal(sheet.B102.v, 'NK-100');
  assert.equal(sheet['!autofilter']?.ref, 'A1:H102');
});
