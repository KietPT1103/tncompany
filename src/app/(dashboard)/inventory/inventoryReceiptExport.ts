import * as XLSX from 'xlsx';
import type { InventoryReceipt } from '@/services/inventoryReceiptService';

type Receipt = Pick<InventoryReceipt, 'status' | 'receiptDate' | 'receiptCode' | 'items' | 'note'>;

// Use whole Excel days so local time zone offsets cannot add a hidden time.
function receiptDay(isoDate: string) {
  const days = (Date.parse(isoDate) - Date.UTC(1899, 11, 30)) / 86400000;
  return { t: 'n', v: days, z: 'dd/mm/yyyy' } as const;
}

export function buildReceiptDetailsWorkbook(receipts: readonly Receipt[]) {
  const rows = receipts.flatMap(receipt => receipt.status !== 'completed' ? [] :
    receipt.items.map(item => [
      receiptDay(receipt.receiptDate), receipt.receiptCode, item.productName,
      item.quantity, item.unit, item.unitCost, item.lineTotal, item.note || receipt.note || '',
    ])
  );
  if (!rows.length) return null;

  const sheet = XLSX.utils.aoa_to_sheet([
    ['Ngày', 'Mã phiếu', 'Tên món', 'Số lượng', 'Đơn vị', 'Đơn giá', 'Thành tiền', 'Ghi chú'],
    ...rows,
  ]);
  sheet['!cols'] = [15, 22, 36, 15, 12, 19, 21, 42].map(wch => ({ wch }));
  sheet['!autofilter'] = { ref: sheet['!ref']! };
  for (let row = 2; row <= rows.length + 1; row++) {
    for (const column of ['F', 'G']) {
      const cell = sheet[column + row];
      cell.z = Number.isInteger(cell.v) ? '#,##0 "đ"' : '#,##0.00 "đ"';
    }
  }
  const book = XLSX.utils.book_new();
  XLSX.utils.book_append_sheet(book, sheet, 'Chi tiết nhập kho');
  return book;
}

export function downloadReceiptDetails(receipts: readonly Receipt[], suffix: string) {
  const book = buildReceiptDetailsWorkbook(receipts);
  if (!book) throw new Error('Không có món đã nhập kho phù hợp với bộ lọc.');
  XLSX.writeFile(book, `chi-tiet-nhap-kho-${suffix}.xlsx`);
}
