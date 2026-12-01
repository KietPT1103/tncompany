import { useCallback, useEffect, useRef, useState } from "react";
import { publicationAction } from "./api";

type Receipt = { entryId: string; checked: boolean; editable: boolean; message: string };
type ReceiptState = { payrollId: string; items: Receipt[]; loading: boolean; error: string };

export function usePayrollReceipts(payrollId: string) {
  const [state, setState] = useState<ReceiptState>({ payrollId, items: [], loading: true, error: "" });
  const [pending, setPending] = useState<string | null>(null);
  const generation = useRef(0);
  const writing = useRef(false);
  const refresh = useCallback(async () => {
    if (writing.current) return;
    const version = ++generation.current;
    setState({ payrollId, items: [], loading: true, error: "" });
    try {
      const result = await publicationAction<{ items: Receipt[] }>(payrollId, "receipts");
      if (version === generation.current) setState({ payrollId, items: result.items, loading: false, error: "" });
    } catch (e) {
      if (version === generation.current) setState({ payrollId, items: [], loading: false, error: (e as Error).message });
    }
  }, [payrollId]);
  useEffect(() => {
    writing.current = false; setPending(null);
    void refresh();
    return () => { ++generation.current; };
  }, [refresh]);

  async function toggle(entryId: string, checked: boolean) {
    if (writing.current || state.payrollId !== payrollId || state.loading) return;
    writing.current = true; setPending(entryId);
    const version = generation.current;
    try {
      const result = await publicationAction<{ item: Receipt }>(payrollId, "receipt", { entryId, checked });
      if (version === generation.current) setState(current => ({ ...current, error: "", items: current.items.map(item => item.entryId === entryId ? result.item : item) }));
    } catch (e) {
      // A timed-out request may have reached Google. Require a fresh read before retrying.
      if (version === generation.current) setState(current => ({ ...current, items: [], error: `${(e as Error).message} Bấm tải lại ký nhận để kiểm tra trạng thái Sheet.` }));
    } finally {
      if (version === generation.current) { writing.current = false; setPending(null); }
    }
  }
  return { ...state, loading: state.loading || state.payrollId !== payrollId, pending, refresh, toggle };
}

export default function PayrollReceiptCheckbox({ receipts, entry }: {
  receipts: ReturnType<typeof usePayrollReceipts>;
  entry: { id?: string; employeeName: string };
}) {
  const item = receipts.items.find(item => item.entryId === entry.id);
  const disabled = receipts.loading || Boolean(receipts.pending) || !item?.editable;
  const message = receipts.error || item?.message || (!item ? "Chỉ áp dụng nhân viên theo giờ có trên Sheet đã cấu hình." : "");
  return <label title={message || "Tích để ghi x, bỏ tích để xóa x trên Sheet"}
    className={`inline-flex min-h-10 items-center gap-2 whitespace-nowrap rounded-md border px-3 text-xs ${disabled ? "cursor-not-allowed border-slate-200 text-slate-400" : "cursor-pointer border-emerald-200 text-emerald-800 hover:bg-emerald-50"}`}
    onClick={event => event.stopPropagation()}>
    <input type="checkbox" className="h-4 w-4 accent-emerald-700" aria-label={`Ký nhận của ${entry.employeeName}`}
      checked={Boolean(item?.checked)} disabled={disabled}
      onChange={event => { if (entry.id) void receipts.toggle(entry.id, event.target.checked); }} />
    {receipts.pending === entry.id ? "Đang lưu…" : item?.checked ? "Đã nhận" : "Ký nhận"}
  </label>;
}
