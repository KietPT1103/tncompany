import type { InventoryIssue } from "@/services/inventoryIssueService";
import { InventoryIssueFormDialog } from "./InventoryIssueFormDialog";
import { issueShiftLabel } from "./inventoryIssueExport";
import { formatInventoryQuantity } from "./quantityPrecision";

const statuses = {
  completed: { label: "Đã trừ kho", color: "bg-emerald-100 text-emerald-800" },
  cancelled: { label: "Đã hủy", color: "bg-rose-100 text-rose-800" },
  draft: { label: "Phiếu nháp", color: "bg-amber-100 text-amber-800" },
};

export function IssueStatus({ status }: { status: InventoryIssue["status"] }) {
  const { label, color } = statuses[status];
  return <span className={`rounded-full px-3 py-1 text-xs font-bold ${color}`}>{label}</span>;
}

export function InventoryIssueDetails({ issue, onClose }: { issue: InventoryIssue; onClose: () => void }) {
  const material = issue.storeId === "warehouse" ? "vật tư" : "nguyên liệu";
  return <InventoryIssueFormDialog details title={`Chi tiết phiếu xuất · ${issue.issueCode}`} busy={false} onClose={onClose}>
    <div className="inventory-issue-items">
      <dl className="grid grid-cols-2 gap-4 break-words p-4 text-sm sm:grid-cols-4">
        <div><dt className="text-slate-500">Ngày xuất</dt><dd className="font-bold">{issue.issueDate.split("-").reverse().join("/")}</dd></div>
        <div><dt className="text-slate-500">Nơi nhận</dt><dd className="font-bold">{issue.destination}</dd></div>
        <div><dt className="text-slate-500">Người xuất</dt><dd className="font-bold">{issue.issuedBy}</dd></div>
        <div><dt className="text-slate-500">Ca</dt><dd className="font-bold">{issueShiftLabel(issue.shiftType)}</dd></div>
        {issue.note && <div className="col-span-full"><dt className="text-slate-500">Ghi chú phiếu</dt><dd className="whitespace-pre-wrap">{issue.note}</dd></div>}
        {issue.status === "cancelled" && <div className="col-span-full text-rose-700"><dt className="font-bold">Lý do hủy</dt><dd className="whitespace-pre-wrap">{issue.cancelReason || "—"}</dd></div>}
      </dl>
      <table className="inventory-issue-lines w-full text-left text-sm">
        <thead><tr><th>Mã {material}</th><th>Tên {material}</th><th className="text-right">Số lượng xuất</th><th>Đơn vị</th><th>Ghi chú</th></tr></thead>
        <tbody>{issue.items.map(item => <tr key={item.id ?? item.ingredientCode}>
          <td data-label={`Mã ${material}`} className="font-semibold text-emerald-800">{item.ingredientCode}</td>
          <td data-label={`Tên ${material}`}>{item.ingredientName}</td>
          <td data-label="Số lượng xuất" className="font-bold tabular-nums sm:text-right">{formatInventoryQuantity(item.quantity)}</td>
          <td data-label="Đơn vị">{item.unit}</td>
          <td data-label="Ghi chú" className="max-w-sm whitespace-pre-wrap break-words">{item.note || "—"}</td>
        </tr>)}</tbody>
      </table>
    </div>
    <footer className="inventory-issue-footer flex flex-wrap items-center justify-between gap-2 border-t bg-slate-50 px-4 py-3 text-sm">
      <IssueStatus status={issue.status} />
      <strong>{issue.items.length} dòng · Tổng lượng {formatInventoryQuantity(issue.totalQuantity)}</strong>
    </footer>
  </InventoryIssueFormDialog>;
}
