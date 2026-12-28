import ExcelJS from "exceljs";
import type { getInventoryIssuePage, InventoryIssue } from "@/services/inventoryIssueService";

type IssueFilters = Omit<Parameters<typeof getInventoryIssuePage>[1], "page" | "limit">;

export function issueShiftLabel(shift: InventoryIssue["shiftType"]) {
  if (!shift) return "Không theo ca";
  return shift === "single" ? "Ca làm việc" : `Ca ${shift.slice(-1)}`;
}

export async function buildInventoryIssueWorkbook(
  storeId: string, filters: IssueFilters, loadPage: typeof getInventoryIssuePage,
) {
  const book = new ExcelJS.Workbook();
  const sheet = book.addWorksheet("Chi tiết xuất kho", { views: [{ state: "frozen", ySplit: 1 }] });
  const material = storeId === "warehouse" ? "vật tư" : "nguyên liệu";
  sheet.columns = [16, 22, 19, 36, 16, 12, 25, 23, 19, 36, 36].map(width => ({ width }));
  const header = sheet.addRow([
    "Ngày xuất", "Mã phiếu", `Mã ${material}`, `Tên ${material}`, "Số lượng xuất", "Đơn vị",
    "Nơi nhận", "Người xuất", "Ca", "Ghi chú", "Ghi chú phiếu",
  ]);
  header.font = { bold: true, color: { argb: "FFFFFFFF" } };
  header.fill = { type: "pattern", pattern: "solid", fgColor: { argb: "FF065F46" } };
  header.height = 22;

  let pages = 1;
  for (let page = 1; page <= pages; page++) {
    const result = await loadPage(storeId, { ...filters, page, limit: 100 });
    pages = result.pagination.pages;
    for (const issue of result.items) {
      if (issue.status !== "completed") continue;
      for (const item of issue.items) {
        const row = sheet.addRow([
          new Date(issue.issueDate), issue.issueCode, item.ingredientCode, item.ingredientName,
          item.quantity, item.unit, issue.destination, issue.issuedBy, issueShiftLabel(issue.shiftType),
          item.note, issue.note,
        ]);
        row.getCell(1).numFmt = "dd/mm/yyyy";
        row.getCell(5).numFmt = Number.isInteger(item.quantity) ? "#,##0" : "#,##0.0#####";
      }
    }
  }
  if (sheet.rowCount === 1) throw new Error(`Không có ${material} đã xuất kho phù hợp với bộ lọc.`);
  sheet.autoFilter = `A1:K${sheet.rowCount}`;
  return book;
}

export async function exportInventoryIssues(
  storeId: string, filters: IssueFilters, loadPage: typeof getInventoryIssuePage,
) {
  const book = await buildInventoryIssueWorkbook(storeId, filters, loadPage);
  const bytes = await book.xlsx.writeBuffer();
  const url = URL.createObjectURL(new Blob([bytes], { type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" }));
  const anchor = document.createElement("a");
  anchor.href = url;
  anchor.download = `chi-tiet-xuat-kho-${storeId}-${filters.dateFrom}_${filters.dateTo}.xlsx`;
  document.body.appendChild(anchor);
  anchor.click();
  anchor.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
