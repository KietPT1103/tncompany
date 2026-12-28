import assert from "node:assert/strict";
import test from "node:test";
import ExcelJS from "exceljs";
import { buildInventoryIssueWorkbook } from "./inventoryIssueExport.ts";

const filters = { dateFrom: "2026-12-01", dateTo: "2026-12-28", keyword: "pha chế" };
const issue = {
  issueDate: "2026-12-28", issueCode: "XK-202612-0085", status: "completed",
  destination: "Quầy pha chế", issuedBy: "Thu Hà", shiftType: "shift_3", note: "Ca tối",
  items: [
    { ingredientCode: "NL01", ingredientName: "Cà phê", quantity: 0.123456, baseQuantity: 123.456, unit: "kg", note: "Rang vừa" },
    { ingredientCode: "NL02", ingredientName: "Sữa", quantity: 3, unit: "hộp", note: "" },
  ],
};
const skipped = ["draft", "cancelled"].map(status => ({ ...issue, status }));

test("exports each issued line across pages using the same store, dates and search", async () => {
  const requests = [];
  const source = await buildInventoryIssueWorkbook("cafe", filters, async (store, query) => {
    requests.push({ store, ...query });
    return {
      items: query.page === 1 ? [...skipped, issue] : [{ ...issue, issueCode: "XK-202612-0084" }],
      pagination: { pages: 2 },
    };
  });
  assert.deepEqual(requests, [1, 2].map(page => ({ store: "cafe", ...filters, page, limit: 100 })));
  const book = new ExcelJS.Workbook();
  await book.xlsx.load(await source.xlsx.writeBuffer());
  const sheet = book.worksheets[0];
  assert.equal(sheet.rowCount, 5);
  assert.equal(sheet.autoFilter, "A1:K5");
  assert.deepEqual(sheet.getRow(2).values.slice(1), [
    new Date("2026-12-28"), issue.issueCode, "NL01", "Cà phê", 0.123456, "kg",
    "Quầy pha chế", "Thu Hà", "Ca 3", "Rang vừa", "Ca tối",
  ]);
  assert.equal(sheet.getCell("D3").value, "Sữa");
  assert.equal(sheet.getCell("B5").value, "XK-202612-0084");
});

test("does not download an empty report or a partial report after a page fails", async () => {
  await assert.rejects(buildInventoryIssueWorkbook("cafe", filters, async () => ({
    items: skipped, pagination: { pages: 1 },
  })), /Không có nguyên liệu/);
  await assert.rejects(buildInventoryIssueWorkbook("cafe", filters, async (_, query) => {
    if (query.page === 2) throw new Error("Page failed");
    return { items: [issue], pagination: { pages: 2 } };
  }), /Page failed/);
});
