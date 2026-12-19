import { useEffect, useRef, useState, type FormEvent } from "react";
import { FileSpreadsheet, RefreshCw, Save } from "lucide-react";
import { useStore } from "@/context/StoreContext";
import { Button } from "@/components/ui/Button";
import { revenueSheetRequest, type RevenueSheetState } from "./api";

const input = "mt-1 min-h-11 w-full min-w-0 rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-900 focus:outline-none focus:ring-2 focus:ring-emerald-600 disabled:opacity-60";
const labels = ["Doanh thu máy", "Chuyển khoản", "Chi", "Thu", "Tiền dư"];
const statusNames = { pending: "Chờ đồng bộ", waiting: "Chưa chốt ngày", synced: "Đã đồng bộ", error: "Cần kiểm tra" };
const money = (amount: number) => amount.toLocaleString("vi-VN") + " đ";

export default function RevenueSheetsPage() {
  const { storeId, setStoreId, stores, storesLoading } = useStore();
  const [month, setMonth] = useState(() => new Date().toLocaleDateString("sv-SE", { timeZone: "Asia/Ho_Chi_Minh" }).slice(0, 7));
  const [state, setState] = useState<RevenueSheetState | null>(null);
  const [url, setUrl] = useState("");
  const [tab, setTab] = useState("");
  const [enabled, setEnabled] = useState(true);
  const [busy, setBusy] = useState<"load" | "save" | "sync" | `day:${string}` | null>("load");
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");
  const [reload, setReload] = useState(0);
  const version = useRef(0);

  useEffect(() => {
    const current = ++version.current;
    setState(null); setUrl(""); setTab(""); setEnabled(true); setBusy("load"); setError(""); setMessage("");
    if (storesLoading || !storeId || !month) return;
    revenueSheetRequest(storeId, month).then(result => {
      if (version.current !== current) return;
      setState(result); setUrl(result.config?.url ?? ""); setTab(result.config?.tab ?? ""); setEnabled(result.enabled);
    }).catch(err => { if (version.current === current) setError(err instanceof Error ? err.message : "Không tải được cấu hình."); })
      .finally(() => { if (version.current === current) setBusy(null); });
    return () => { version.current++; };
  }, [storeId, month, storesLoading, reload]);

  const dirty = url.trim() !== (state?.config?.url ?? "") || tab.trim() !== (state?.config?.tab ?? "") || enabled !== state?.enabled;
  async function run(action: "save" | "sync" | "syncDay", date?: string) {
    if (busy || !state) return;
    const current = version.current;
    setBusy(action === "syncDay" ? `day:${date}` : action); setError(""); setMessage("");
    try {
      const body = action === "save" ? { action, config: { url: url.trim(), tab: tab.trim() }, enabled } : action === "syncDay" ? { action, date } : { action };
      const result = await revenueSheetRequest(storeId, month, body);
      if (version.current !== current) return;
      setState(previous => ({ ...result, serviceEmail: result.serviceEmail ?? previous?.serviceEmail }));
      setUrl(result.config?.url ?? ""); setTab(result.config?.tab ?? ""); setEnabled(result.enabled);
      if (action === "save") setMessage("Đã lưu cấu hình. Có thể đồng bộ các ngày đã chốt ngay bên dưới.");
      else if (action === "syncDay") {
        const day = result.days.find(item => item.date === date);
        const label = date?.split("-").reverse().join("/");
        if (day?.status === "synced") setMessage(`Đã đồng bộ ngày ${label}.`);
        else setError(`Chưa đồng bộ được ngày ${label}. ${day?.error ?? ""}`.trim());
      }
      else if (result.days.some(day => day.status === "error")) setError("Có ngày chưa đồng bộ được. Xem lỗi từng ngày bên dưới rồi thử lại.");
      else setMessage(result.days.some(day => day.status === "synced") ? "Đã đồng bộ các ngày đã chốt." : "Chưa có ngày đã chốt để đồng bộ.");
    } catch (err) { if (version.current === current) setError(err instanceof Error ? err.message : "Không thực hiện được thao tác."); }
    finally { if (version.current === current) setBusy(null); }
  }
  function submit(event: FormEvent) { event.preventDefault(); void run("save"); }

  return <div className="mx-auto w-full min-w-0 max-w-6xl space-y-5 p-3 text-slate-900 sm:p-6">
    <header className="flex flex-wrap items-start justify-between gap-3">
      <div><h1 className="flex items-center gap-2 text-xl font-bold sm:text-2xl"><FileSpreadsheet className="h-6 w-6 shrink-0 text-emerald-700" />Sheet doanh thu</h1><p className="mt-1 text-sm text-slate-600">Liên kết Sheet theo quầy và tháng, tự điền số liệu khi chốt ngày kinh doanh.</p></div>
      <Button variant="outline" disabled={!!busy} onClick={() => setReload(value => value + 1)} className="min-h-11 gap-2"><RefreshCw className="h-4 w-4" />Tải lại</Button>
    </header>
    <section className="grid gap-4 rounded-xl border border-slate-200 bg-white p-4 sm:grid-cols-2 sm:p-5" aria-label="Chọn quầy và tháng">
      <label className="min-w-0 text-sm font-semibold">Quầy<select className={input} value={storeId} disabled={!!busy} onChange={event => setStoreId(event.target.value)}>{stores.map(store => <option key={store.id} value={store.id}>{store.name}{store.deletedAt ? " (đã ngừng)" : ""}</option>)}</select></label>
      <label className="min-w-0 text-sm font-semibold">Tháng<input className={input} type="month" required min="2000-01" max="2099-12" value={month} disabled={!!busy} onChange={event => { if (event.target.value) setMonth(event.target.value); }} /></label>
    </section>
    {error && <p role="alert" className="break-words rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{error}</p>}
    {message && <p role="status" className="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900">{message}</p>}
    {busy === "load" ? <p role="status" className="p-4 text-sm text-slate-600">Đang tải cấu hình và số liệu…</p> : state && <>
      <form onSubmit={submit} className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
        <h2 className="text-lg font-semibold">Liên kết tháng {month.slice(5)}/{month.slice(0, 4)}</h2>
        <fieldset disabled={!!busy} className="min-w-0 space-y-4">
          <label className="block text-sm font-semibold">Link Google Sheets<input type="url" required className={input} value={url} onChange={event => setUrl(event.target.value)} placeholder="https://docs.google.com/spreadsheets/d/.../edit" /></label>
          <label className="block text-sm font-semibold">Tên tab<input required className={input} value={tab} onChange={event => setTab(event.target.value)} placeholder="Ví dụ: Tháng 12" /><span className="mt-1 block text-xs font-normal text-slate-500">Tên tab ở thanh phía dưới của Google Sheets. Mỗi quầy và tháng dùng một tab riêng.</span></label>
          <label className="flex items-center gap-3 text-sm font-semibold"><input type="checkbox" className="h-5 w-5 accent-emerald-700" checked={enabled} onChange={event => setEnabled(event.target.checked)} />Bật đồng bộ tự động</label>
        </fieldset>
        <div className="space-y-2 rounded-lg bg-slate-50 p-3 text-sm text-slate-600">
          {state.serviceEmail ? <p>Chia sẻ Sheet với quyền <strong>Người chỉnh sửa</strong> cho: <span className="break-all font-semibold text-emerald-900">{state.serviceEmail}</span></p> : <p>Máy chủ chưa cấu hình tài khoản Google. Cần thiết lập tài khoản trước khi lưu và đồng bộ.</p>}
          <p>Cột A là ngày; B–F lần lượt là Doanh thu máy, Chuyển khoản, Chi, Thu, Tiền dư. Giữ công thức ở cột G (Tiền bàn giao). Chuẩn bị đủ dòng ngày cho tháng.</p>
          <p>Tiền dư = tiền mặt thực đếm − tiền mặt dự kiến; số âm là thiếu tiền. Chuyển tiền giữa ca không tính vào Thu.</p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Button type="submit" disabled={!!busy || !url.trim() || !tab.trim()} className="min-h-11 gap-2"><Save className="h-4 w-4" />{busy === "save" ? "Đang lưu…" : "Lưu cấu hình"}</Button>
          <Button type="button" variant="outline" disabled={!!busy || !state.config || !state.enabled || dirty} onClick={() => void run("sync")} className="min-h-11 gap-2"><RefreshCw className={`h-4 w-4 ${busy === "sync" ? "animate-spin" : ""}`} />{busy === "sync" ? "Đang đồng bộ…" : "Đồng bộ tháng"}</Button>
        </div>
        {dirty && state.config && <p className="text-sm text-amber-800">Lưu thay đổi trước khi đồng bộ.</p>}
      </form>
      <section className="space-y-3" aria-label="Trạng thái theo ngày">
        <h2 className="text-lg font-semibold">Số liệu theo ngày kinh doanh</h2>
        <p className="text-sm text-slate-600">Chỉ đồng bộ khi đã đóng ca cuối và không còn ca mở. Ca qua nửa đêm vẫn tính vào ngày kinh doanh ban đầu. Tác vụ tự động kiểm tra mỗi phút khi máy chủ đã được thiết lập.</p>
        {!state.days.length && <p className="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-500">Chưa có ca trong tháng này.</p>}
        {state.days.map(day => <article key={day.date} className="rounded-xl border border-slate-200 bg-white p-4">
          <div className="flex flex-wrap items-center justify-between gap-2"><h3 className="font-semibold">{day.date.split("-").reverse().join("/")}</h3><div className="flex flex-wrap items-center gap-2"><span className={`rounded-full px-3 py-1 text-xs font-semibold ${day.status === "synced" ? "bg-emerald-100 text-emerald-800" : day.status === "error" ? "bg-rose-100 text-rose-800" : "bg-slate-100 text-slate-700"}`}>{state.config ? statusNames[day.status] : "Chưa liên kết Sheet"}</span>
            {state.config && state.enabled && day.ready && <Button type="button" variant="outline" disabled={!!busy || dirty} onClick={() => void run("syncDay", day.date)} className="min-h-9 gap-1.5 px-3 text-xs"><RefreshCw className={`h-3.5 w-3.5 ${busy === `day:${day.date}` ? "animate-spin" : ""}`} />{busy === `day:${day.date}` ? "Đang đồng bộ…" : "Đồng bộ ngày"}</Button>}</div></div>
          <dl className="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">{labels.map((label, index) => <div key={label} className="min-w-0"><dt className="text-xs text-slate-500">{label}</dt><dd className="mt-1 break-words text-sm font-semibold tabular-nums">{money(day.values[index])}</dd></div>)}</dl>
          {day.error && <p className="mt-3 break-words text-sm text-rose-700">{day.error}</p>}
          {!!((day.unassignedBills ?? 0) + (day.unassignedVouchers ?? 0)) && <p className="mt-3 text-xs text-amber-800">Có {day.unassignedBills ?? 0} hóa đơn và {day.unassignedVouchers ?? 0} phiếu chưa gắn ca, tính theo ngày phát sinh. Tiền dư đã đối chiếu cả các khoản này.</p>}
          {day.cleared && <p className="mt-3 text-xs text-slate-600">Ngày này từng được đồng bộ nhưng không còn giao dịch sau điều chỉnh. Các cột B–F được đưa về 0.</p>}
          {day.reconciledWithoutShift && <p className="mt-3 text-xs text-amber-800">Các ca đã chuyển khỏi ngày từng đồng bộ này. Giữ giao dịch chưa gắn ca và đối chiếu với tiền thực đếm còn lại là 0.</p>}
          {day.syncedAt && <p className="mt-3 text-xs text-slate-500">Lần ghi thành công gần nhất: {day.syncedAt}</p>}
        </article>)}
      </section>
    </>}
  </div>;
}
