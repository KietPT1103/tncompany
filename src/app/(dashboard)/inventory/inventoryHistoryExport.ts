import ExcelJS from "exceljs";
import type { InventoryHistoryEntry, InventoryHistoryItem } from "@/services/inventoryHistoryService";
import { formatVietnamTime } from "@/lib/vietnamDateTime";

type HistoryRow = { entry: InventoryHistoryEntry; item: InventoryHistoryItem };
type HistoryFilters = { storeId: string; dateFrom: string; dateTo: string; type: "all" | InventoryHistoryEntry["type"]; query: string };
const types = { all: "Tất cả", receipt: "Nhập kho", issue: "Xuất kho", check: "Kiểm kho / sửa tồn" };
const statuses = { pending_explanation: "Chờ giải trình", draft: "Nháp", completed: "Hoàn thành", cancelled: "Đã hủy", deleted: "Đã xóa" };

export function buildInventoryHistoryWorkbook(rows: readonly HistoryRow[], filters: HistoryFilters) {
  const book = new ExcelJS.Workbook();
  book.creator = "TN Services";
  const sheet = book.addWorksheet("Lịch sử kho", { views: [{ state: "frozen", ySplit: 6 }] });
  sheet.columns = [22,22,24,16,36,18,18,18,14,22,24,26,30,24,40].map(width => ({width}));
  for (let row = 1; row <= 3; row++) sheet.mergeCells(row,1,row,15);
  sheet.getCell("A1").value = "LỊCH SỬ THAY ĐỔI TỒN KHO";
  sheet.getCell("A1").font = {bold:true,size:18,color:{argb:"FF065F46"}};
  sheet.getCell("A2").value = `Kho: ${filters.storeId} · Từ ${filters.dateFrom} đến ${filters.dateTo}`;
  sheet.getCell("A3").value = `Loại: ${types[filters.type]} · Từ khóa: ${filters.query.trim() || "Tất cả"} · ${rows.length} dòng`;
  sheet.getRow(6).values = ["Ngày / giờ","Loại","Mã phiếu","Mã NL","Tên nguyên liệu","Số lượng","Tồn trước","Tồn sau","Đơn vị","Đơn giá","Thành tiền","Người nhập/xuất","NCC/Nơi nhận","Trạng thái","Ghi chú"];
  sheet.getRow(6).eachCell(cell => {
    cell.font = {bold:true,color:{argb:"FFFFFFFF"}};
    cell.fill = {type:"pattern",pattern:"solid",fgColor:{argb:"FF065F46"}};
  });
  for (const {entry,item} of rows) {
    const row = sheet.addRow([
      `${entry.date}${entry.createdAt ? " " + formatVietnamTime(entry.createdAt, "UTC") : ""}`,
      types[entry.type],entry.code,item.ingredientCode,item.ingredientName,item.quantity,
      item.stockBefore ?? null,item.stockAfter ?? null,item.unit,
      entry.type === "receipt" ? item.unitCost : null,
      entry.type === "receipt" ? item.lineTotal : null,
      entry.actorName,entry.counterpart,statuses[entry.status] || entry.status,item.note || entry.note || "",
    ]);
    for (const column of [6,7,8]) row.getCell(column).numFmt = "#,##0.###";
    for (const column of [10,11]) row.getCell(column).numFmt = '#,##0.00 "₫"';
  }
  sheet.autoFilter = {from:{row:6,column:1},to:{row:Math.max(6,rows.length+6),column:15}};
  return book;
}

export async function exportInventoryHistory(rows: readonly HistoryRow[], filters: HistoryFilters) {
  const bytes = await buildInventoryHistoryWorkbook(rows, filters).xlsx.writeBuffer();
  const url = URL.createObjectURL(new Blob([bytes], {type:"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"}));
  const anchor = document.createElement("a");
  anchor.href = url;
  anchor.download = `lich-su-kho-${filters.storeId}-${filters.type}-${filters.dateFrom}-${filters.dateTo}.xlsx`;
  document.body.appendChild(anchor);
  anchor.click();
  anchor.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
