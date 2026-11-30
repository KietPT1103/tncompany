import { useEffect, useRef, useState } from "react";
import { ArrowLeft, CalendarDays, Clock3, Wallet, Search, Loader2 } from "lucide-react";
import { lookupCatalog, lookupPayslip, type LookupCatalog, type Payslip } from "./api";

const money = (value: number) => value.toLocaleString("vi-VN") + " đ";
const date = (value: string) => value ? value.slice(0, 10).split("-").reverse().join("/") : "—";
const time = (value: string) => value?.match(/(?:T|\s)(\d{2}:\d{2})/)?.[1] || value || "—";
const field = "mt-2 min-h-12 w-full rounded-xl border border-slate-300 bg-white px-3 text-base outline-none focus:border-emerald-600 focus:ring-2 focus:ring-emerald-100 disabled:bg-slate-100";

export default function PayrollLookupPage() {
  const [catalog, setCatalog] = useState<LookupCatalog>({ stores: [], periods: [] });
  const [storeId, setStore] = useState(""); const [periodId, setPeriod] = useState("");
  const [code, setCode] = useState(""); const [confirmCode, setConfirm] = useState("");
  const [slip, setSlip] = useState<Payslip | null>(null); const [loading, setLoading] = useState(true); const [busy, setBusy] = useState(false); const [error, setError] = useState("");
  const request = useRef(0);
  useEffect(() => { let live = true; lookupCatalog().then(data => { if (live) setCatalog(data); }).catch(e => { if (live) setError(e.message); }).finally(() => { if (live) setLoading(false); }); return () => { live = false; }; }, []);
  const periods = catalog.periods.filter(p => p.storeId === storeId);
  const entry = slip?.entry;
  const storeName = catalog.stores.find(s => s.id === storeId)?.name;
  return <main className="min-h-screen bg-slate-50 px-4 py-6 text-slate-900 sm:py-12">
    <div className="mx-auto max-w-3xl">
      <header className="mb-6 flex items-center gap-3"><span className="rounded-2xl bg-emerald-800 p-3 text-white"><Wallet className="h-6 w-6" /></span><div><p className="text-xs font-semibold uppercase tracking-widest text-emerald-800">T&N Company</p><h1 className="text-2xl font-bold">Tra cứu phiếu lương</h1></div></header>
      {!slip ? <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-8">
        <h2 className="text-lg font-semibold">Thông tin tra cứu</h2><p className="mt-1 text-sm text-slate-500">Chọn quầy và đợt lương, sau đó nhập mã trên máy chấm công.</p>
        <form className="mt-6 space-y-4" onSubmit={async e => { e.preventDefault(); setError(""); if (code.trim() !== confirmCode.trim()) { setError("Mã nhập lại chưa trùng khớp."); return; } const version = ++request.current; setBusy(true); try { const data = await lookupPayslip({ storeId, periodId, code: code.trim(), confirmCode: confirmCode.trim() }); if (request.current === version) setSlip(data); } catch (e) { if (request.current === version) setError((e as Error).message); } finally { if (request.current === version) setBusy(false); } }}>
          <label className="block text-sm font-medium">Quầy<select required className={field} value={storeId} disabled={loading || busy} onChange={e => { setStore(e.target.value); setPeriod(""); setCode(""); setConfirm(""); setError(""); }}><option value="">{loading ? "Đang tải…" : "Chọn quầy"}</option>{catalog.stores.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}</select></label>
          <label className="block text-sm font-medium">Đợt lương<select required className={field} value={periodId} disabled={!storeId || busy} onChange={e => { setPeriod(e.target.value); setError(""); }}><option value="">Chọn đợt đã công bố</option>{periods.map(p => <option key={p.id} value={p.id}>{p.name} · {date(p.startDate)} – {date(p.endDate)}</option>)}</select></label>
          <div className="grid gap-4 sm:grid-cols-2"><label className="block text-sm font-medium">Mã nhân viên<input required maxLength={100} inputMode="numeric" autoComplete="off" className={field} placeholder="Ví dụ: 001" value={code} disabled={busy} onChange={e => setCode(e.target.value)} /></label><label className="block text-sm font-medium">Nhập lại mã nhân viên<input required maxLength={100} inputMode="numeric" autoComplete="off" className={field} placeholder="Nhập lại mã ở trên" value={confirmCode} disabled={busy} onChange={e => setConfirm(e.target.value)} /></label></div>
          {error && <p role="alert" className="rounded-xl bg-rose-50 p-3 text-sm text-rose-700">{error}</p>}
          {!loading && !catalog.stores.length && <p className="text-sm text-slate-500">Chưa có đợt lương được công bố.</p>}
          <button disabled={busy || loading || !periodId} className="flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-emerald-800 px-4 font-semibold text-white disabled:opacity-50">{busy ? <Loader2 className="h-5 w-5 animate-spin" /> : <Search className="h-5 w-5" />}Xem thông tin lương</button>
        </form>
      </section> : entry && <div className="space-y-4">
        <button className="flex min-h-11 items-center gap-2 text-sm font-semibold text-emerald-800" onClick={() => { setSlip(null); setCode(""); setConfirm(""); }}><ArrowLeft className="h-4 w-4" />Tra cứu lại</button>
        <section className="rounded-2xl bg-emerald-900 p-5 text-white sm:p-7"><p className="text-sm text-emerald-200">{storeName} · {slip.period.name}</p><h2 className="mt-2 text-2xl font-bold">{entry.name}</h2><p className="mt-1 text-sm text-emerald-100">Mã {entry.code} · {entry.role}</p><p className="mt-4 flex items-center gap-2 text-sm"><CalendarDays className="h-4 w-4" />{date(slip.period.startDate)} – {date(slip.period.endDate)}</p><p className="mt-6 text-sm text-emerald-200">{entry.net === null ? "Tổng lương trước ứng" : "Thực nhận còn lại"}</p><p className="mt-1 text-3xl font-bold sm:text-4xl">{money(entry.net ?? entry.total)}</p></section>
        <section className="rounded-2xl border bg-white p-5 sm:p-7"><h3 className="text-lg font-semibold">Chi tiết tiền lương</h3><dl className="mt-4 space-y-4">
          {[["Tổng giờ tính lương", `${entry.hours} giờ`], ["Đơn giá theo giờ", money(entry.hourlyRate)], ...(entry.multiplier !== 1 ? [["Hệ số lương", `${entry.multiplier}×`]] : []), ["Tiền công", money(entry.basePay)], [`Bonus cuối tuần · ${entry.weekendHours} giờ × ${money(entry.weekendRate)}`, money(entry.weekendBonus)]].map(([label, value]) => <div key={label} className="flex justify-between gap-4 text-sm"><dt className="text-slate-500">{label}</dt><dd className="shrink-0 font-semibold">{value}</dd></div>)}
          {entry.attendanceBonus > 0 && <div className="flex justify-between gap-4 text-sm"><dt>Thưởng chuyên cần</dt><dd className="shrink-0 text-emerald-700">+{money(entry.attendanceBonus)}</dd></div>}
          {entry.allowances.map((a, i) => <div key={`a${i}`} className="flex justify-between gap-4 text-sm"><dt>Phụ cấp · {a.name}</dt><dd className="shrink-0 text-emerald-700">+{money(a.amount)}</dd></div>)}
          {entry.deductions.map((d, i) => <div key={`d${i}`} className="flex justify-between gap-4 text-sm"><dt>Khấu trừ · {d.reason}{d.date ? ` (${date(d.date)})` : ""}</dt><dd className="shrink-0 text-rose-700">−{money(d.amount)}</dd></div>)}
          <div className="flex justify-between border-t pt-4 font-semibold"><dt>Tổng lương trước ứng</dt><dd>{money(entry.total)}</dd></div>
          <div className="flex justify-between gap-4 text-sm"><dt>Đã ứng</dt><dd>{entry.advance === null ? "Chưa đối soát tiền ứng" : money(entry.advance)}</dd></div>
          {entry.net !== null && <div className="flex justify-between font-bold text-emerald-800"><dt>Thực nhận còn lại</dt><dd>{money(entry.net)}</dd></div>}
        </dl>{entry.note && <div className="mt-5 whitespace-pre-wrap break-words rounded-xl bg-amber-50 p-4 text-sm"><strong>Ghi chú</strong><p className="mt-1">{entry.note}</p></div>}</section>
        <section className="rounded-2xl border bg-white p-5 sm:p-7"><h3 className="flex items-center gap-2 text-lg font-semibold"><Clock3 className="h-5 w-5 text-emerald-700" />Công từng ngày</h3><div className="mt-4 grid gap-3 sm:grid-cols-2">{entry.shifts.map((s, i) => <article key={i} className="rounded-xl border border-slate-200 p-4"><div className="flex justify-between gap-2"><span className="font-semibold">{date(s.date)}</span><span className="font-semibold text-emerald-800">{s.hours} giờ</span></div><p className="mt-2 text-sm text-slate-500">{time(s.inTime)} – {time(s.outTime)}</p>{s.isWeekend && <p className="mt-2 text-xs text-emerald-700">Cuối tuần</p>}{s.hourlyRateOverride && <p className="mt-1 text-xs">Đơn giá ca: {money(s.hourlyRateOverride)}</p>}{!s.isValid && <p className="mt-1 text-xs text-amber-700">Ca cần kiểm tra</p>}</article>)}</div>{!entry.shifts.length && <p className="mt-3 text-sm text-slate-500">Đợt này chưa có chi tiết ca làm được lưu.</p>}</section>
      </div>}
      <p className="mt-6 text-center text-xs text-slate-400">Nếu thông tin chưa đúng, vui lòng liên hệ quản lý để kiểm tra.</p>
    </div>
  </main>;
}
