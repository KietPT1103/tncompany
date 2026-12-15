import { useEffect, useState } from "react";
import { ChevronDown, ExternalLink, FileSpreadsheet, Loader2 } from "lucide-react";
import { publicationAction, publicationGet, type Comparison, type PublicationState, type SheetConfig } from "./api";

const defaults: SheetConfig = { url: "", tab: "", prefix: "", columns: { code: "A", name: "B", role: "C", hours: "D", weekend: "F", total: "G", net: "H", receipt: "I" } };
const labels: Record<string, string> = { code: "Mã đồng bộ", name: "Tên nhân viên", role: "Vai trò", hours: "Số giờ", weekend: "Giờ cuối tuần", total: "Tổng tiền", net: "Thực nhận còn lại", receipt: "Ký nhận (tùy chọn)" };
const status: Record<string, string> = { ready: "Sẵn sàng cập nhật", missing: "Chưa có trên Sheet", duplicate: "Mã trùng", error: "Thiếu mã / lỗi dữ liệu, công thức", matched: "Khớp", different: "Lệch lương", hours_changed: "Giờ chưa khớp" };
const money = (value?: number) => value === undefined ? "—" : value.toLocaleString("vi-VN") + " đ";
const input = "mt-1 min-h-10 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm disabled:bg-slate-100";
const button = "min-h-10 rounded-lg border border-slate-300 bg-white px-3 text-sm font-semibold disabled:opacity-50";

export default function PayrollPublicationPanel({ payrollId, storeId, beforeAction, onSheetChange }: { payrollId: string; storeId: string; beforeAction?: () => Promise<void>; onSheetChange?: () => void }) {
  const [open, setOpen] = useState(false); const [state, setState] = useState<PublicationState | null>(null);
  const [config, setConfig] = useState<SheetConfig>({ ...defaults, prefix: storeId.toUpperCase() });
  const [savedConfig, setSavedConfig] = useState(""); const [items, setItems] = useState<Comparison[]>([]);
  const [busy, setBusy] = useState(false); const [error, setError] = useState(""); const [message, setMessage] = useState("");
  const [templates, setTemplates] = useState<{ role: string; row: number }[]>([]);
  const [roles, setRoles] = useState<Record<string, string>>({});
  const [selected, setSelected] = useState(""); const [template, setTemplate] = useState(""); const [target, setTarget] = useState("");
  const [confirmation, setConfirmation] = useState<"publish" | "unpublish" | null>(null);
  const dirty = JSON.stringify(config) !== savedConfig;
  useEffect(() => { let live = true; setState(null); setError(""); setItems([]); setSavedConfig(""); setConfirmation(null);
    setTemplates([]); setRoles({}); setSelected("");
    publicationGet(payrollId).then(data => { if (!live) return; setState(data); const next = data.config ? { ...data.config, columns: { receipt: "", ...data.config.columns } } : { ...defaults, prefix: storeId.toUpperCase() }; setConfig(next); setSavedConfig(data.config ? JSON.stringify(next) : ""); setItems(data.reconciliation?.items || []); }).catch(e => { if (live) setError(e.message); }); return () => { live = false; };
  }, [payrollId, storeId]);
  async function run(action: string, values = {}) {
    setBusy(true); setError(""); setMessage("");
    try {
      await beforeAction?.();
      const result = await publicationAction(payrollId, action, values);
      if (["save", "preview", "add", "sync"].includes(action)) {
        setTemplates(result.templates ?? []);
        setRoles({});
        setSelected("");
      }
      if (result.items) setItems(result.items);
      if (action === "save") { const next = { ...result.config, columns: { receipt: "", ...result.config.columns } }; setConfig(next); setSavedConfig(JSON.stringify(next)); setState(current => current ? { ...current, config: result.config } : current); setItems([]); setMessage("Đã lưu cấu hình."); }
      if (action === "check") setMessage(`Kết nối thành công · ${result.rowCount} dòng.`);
      if (action === "sync") setMessage("Đã cập nhật giờ và đọc lại kết quả Sheet. Kiểm tra các dòng chưa khớp bên dưới.");
      if (action === "add") { setItems([]); setMessage(`Đã thêm ${Number(result.added)} nhân viên. Kiểm tra công thức lương trên Sheet, sau đó xem trước và đồng bộ lại.`); }
      if (["save", "add", "sync"].includes(action)) onSheetChange?.();
      if (action === "publish" || action === "unpublish") { setState(await publicationGet(payrollId)); setMessage(action === "publish" ? "Đã công bố phiếu lương cho nhân viên theo giờ." : "Đã thu hồi phiếu lương."); setConfirmation(null); }
    } catch (e) { setError((e as Error).message); } finally { setBusy(false); }
  }
  const missing = items.filter(i => i.status === "missing");
  const choices = missing.filter(i => roles[i.key]).map(i => ({ key: i.key, role: roles[i.key] }));
  return <section className="rounded-lg border border-slate-200 bg-white">
    <button type="button" className="flex min-h-12 w-full items-center justify-between gap-3 px-4 py-3 text-left" onClick={() => setOpen(!open)} aria-expanded={open}><span className="flex items-center gap-2 text-sm font-semibold"><FileSpreadsheet className="h-4 w-4 text-emerald-700" />Đồng bộ Sheet & công bố phiếu lương</span><span className="flex items-center gap-2 text-xs text-slate-500">{state?.publishedAt ? "Đã công bố" : "Chưa công bố"}<ChevronDown className={`h-4 w-4 ${open ? "rotate-180" : ""}`} /></span></button>
    {open && <div className="space-y-4 border-t p-4">
      <p className="text-sm text-slate-600">Chỉ áp dụng nhân viên theo giờ. Lương tháng và công thức trên các dòng hiện có được giữ nguyên.</p>
      {!state && !error && <p className="text-sm text-slate-500">Đang tải cấu hình…</p>}
      <fieldset disabled={busy || !state} className="space-y-4">
        <div className="grid gap-3 md:grid-cols-2"><label className="text-sm">Link Google Sheet<input type="url" className={input} placeholder="https://docs.google.com/spreadsheets/d/…" value={config.url} onChange={e => setConfig({ ...config, url: e.target.value })} /></label><label className="text-sm">Tên tab của đợt lương<input className={input} value={config.tab} onChange={e => setConfig({ ...config, tab: e.target.value })} /></label></div>
        <label className="block max-w-sm text-sm">Tiền tố mã quầy trên Sheet<input className={input} placeholder="CF" value={config.prefix} onChange={e => setConfig({ ...config, prefix: e.target.value })} /><span className="mt-1 block text-xs text-slate-500">Ví dụ: {config.prefix || "CF"}-001. Nhân viên tra cứu vẫn nhập 001.</span></label>
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-7">{Object.keys(labels).map(key => <label key={key} className="text-xs text-slate-600">Cột {labels[key]}<input maxLength={2} className={input} value={config.columns[key]} onChange={e => setConfig({ ...config, columns: { ...config.columns, [key]: e.target.value.toUpperCase() } })} /></label>)}</div>
        <p className="break-all rounded-lg bg-slate-50 p-3 text-xs text-slate-600">{state?.serviceEmail ? <>Chia sẻ quyền chỉnh sửa Sheet cho: <strong>{state.serviceEmail}</strong></> : "Máy chủ chưa cấu hình tài khoản Google. Xem docs/payroll-sheet-setup.md để kết nối."}</p>
        <div className="flex flex-wrap gap-2"><button className={button} onClick={() => void run("save", { config })}>Lưu cấu hình</button><button className={button} disabled={dirty} onClick={() => void run("check")}>Kiểm tra kết nối</button><button className={button} disabled={dirty} onClick={() => void run("preview")}>Xem trước đồng bộ</button><button className="min-h-10 rounded-lg bg-emerald-800 px-3 text-sm font-semibold text-white disabled:opacity-50" disabled={dirty || !items.length} onClick={() => void run("sync")}>Đồng bộ giờ & đối soát</button></div>
        {dirty && config.url && <p className="text-xs text-amber-700">Lưu cấu hình trước khi đồng bộ.</p>}
        {missing.length > 0 && <div className="space-y-3 rounded-xl border border-amber-200 bg-amber-50 p-3"><h3 className="text-sm font-semibold">Thêm nhân viên chưa có trên Sheet</h3>
          <p className="text-xs text-slate-600">Chọn vai trò trên Sheet của quầy {config.prefix}. Hệ thống sẽ chèn dòng mới ngay dưới người cuối cùng có cùng vai trò tại quầy này. Thực nhận ban đầu bằng Tổng tiền.</p>
          {templates.length ? <>
            <div className="max-h-96 divide-y divide-amber-100 overflow-y-auto rounded-lg bg-white px-3">
              {missing.map(item => (
                <label key={item.key} className="grid items-center gap-1 py-2 text-sm sm:grid-cols-2">
                  <span>{item.key} · {item.name}</span>
                  <select className={input} disabled={dirty} value={roles[item.key] ?? ""}
                    onChange={event => setRoles({ ...roles, [item.key]: event.target.value })}>
                    <option value="">Bỏ qua</option>
                    {templates.map(t => <option key={t.role} value={t.role}>{t.role} · sau dòng {t.row}</option>)}
                  </select>
                </label>
              ))}
            </div>
            <button type="button" className="min-h-10 rounded-lg bg-emerald-800 px-3 text-sm font-semibold text-white disabled:opacity-50"
              disabled={dirty || !choices.length} onClick={() => void run("add", { choices })}>
              Xác nhận thêm {choices.length}/{missing.length} nhân viên
            </button>
          </> : <p className="text-sm">Bấm Xem trước đồng bộ để tải vai trò. Nếu danh sách vẫn trống, kiểm tra tiền tố mã quầy và cột Vai trò trên Sheet.</p>}
          <details className="space-y-3"><summary className="cursor-pointer text-sm">Thêm thủ công từng người</summary>
          <p className="text-xs text-slate-600">Chọn dòng mẫu đúng nhóm và dòng đích trống đã có trong tab. Sao chép công thức; không sao chép khoản ứng cá nhân. Kiểm tra đơn giá và công thức sau khi thêm.</p><div className="grid gap-3 sm:grid-cols-3"><label className="text-xs">Nhân viên<select className={input} value={selected} onChange={e => setSelected(e.target.value)}><option value="">Chọn nhân viên</option>{missing.map(i => <option key={i.key} value={i.key}>{i.key} · {i.name}</option>)}</select></label><label className="text-xs">Dòng mẫu<input type="number" min={2} max={5000} className={input} value={template} onChange={e => setTemplate(e.target.value)} /></label><label className="text-xs">Dòng đích trống<input type="number" min={2} max={5000} className={input} value={target} onChange={e => setTarget(e.target.value)} /></label></div>{selected && template && target && <p className="text-xs">Sẽ thêm {selected} vào dòng {target}, lấy công thức từ dòng {template}; Thực nhận ban đầu bằng Tổng tiền.</p>}<button className={button} disabled={!selected || !template || !target || dirty} onClick={() => void run("add", { key: selected, templateRow: Number(template), targetRow: Number(target) })}>Xác nhận thêm dòng</button></details></div>}
      </fieldset>
      {busy && <p role="status" className="flex items-center gap-2 text-sm text-emerald-700"><Loader2 className="h-4 w-4 animate-spin" />Đang xử lý…</p>}{error && <p role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-700">{error}</p>}{message && <p role="status" className="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{message}</p>}
      {items.length > 0 && <div className="space-y-2"><p className="text-sm font-semibold">{items.filter(i => i.status === "matched").length}/{items.length} dòng khớp · {items.filter(i => !["matched", "ready"].includes(i.status)).length} dòng cần kiểm tra</p><div className="max-h-96 space-y-2 overflow-y-auto">{[...items].sort((a,b) => Number(a.status === "matched") - Number(b.status === "matched")).map(i => <article key={i.key} className={`rounded-lg border p-3 text-sm ${i.status === "matched" ? "border-emerald-100 bg-emerald-50/40" : "border-slate-200"}`}><div className="flex flex-wrap justify-between gap-2"><strong>{i.name} · {i.key}</strong><span className={i.status === "matched" ? "text-emerald-700" : "text-amber-800"}>{status[i.status] || i.status}</span></div><div className="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-xs text-slate-600"><span>Giờ: {i.hours} · cuối tuần: {i.weekend}</span><span>Web: {money(i.webTotal)}</span>{i.sheetTotal !== undefined && <span>Sheet: {money(i.sheetTotal)} · Lệch: {money(i.difference)}</span>}{i.row && <a className="underline" href={`${config.url.split("#")[0]}#range=${encodeURIComponent(`'${config.tab.replace(/'/g, "''")}'!${config.columns.total}${i.row}`)}`} target="_blank" rel="noreferrer">Dòng {i.row}</a>}</div></article>)}</div></div>}
      <div className="space-y-3 border-t pt-4"><div className="flex flex-wrap items-center gap-2"><a href="/tra-cuu-luong" target="_blank" rel="noreferrer" className="mr-auto flex min-h-10 items-center gap-2 text-sm text-emerald-800 underline">Mở trang tra cứu nhân viên<ExternalLink className="h-4 w-4" /></a><button disabled={busy || !state || (Boolean(state.config) && dirty)} className={button} onClick={() => setConfirmation("publish")}>{state?.publishedAt ? "Công bố lại" : "Công bố phiếu lương"}</button>{state?.publishedAt && <button disabled={busy} className={`${button} text-rose-700`} onClick={() => setConfirmation("unpublish")}>Thu hồi công bố</button>}</div>
        {confirmation && <div role="alert" className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm"><p>{confirmation === "publish" ? "Công bố số liệu hiện tại cho nhân viên theo giờ? Khi có Sheet, mọi dòng phải đối soát khớp. Không có mật khẩu; người biết quầy và mã có thể xem phiếu." : "Thu hồi toàn bộ phiếu đã công bố của đợt này?"}</p><div className="mt-3 flex gap-2"><button disabled={busy} className={button} onClick={() => void run(confirmation)}>Xác nhận</button><button disabled={busy} className={button} onClick={() => setConfirmation(null)}>Hủy</button></div></div>}
      </div>
    </div>}
  </section>;
}
