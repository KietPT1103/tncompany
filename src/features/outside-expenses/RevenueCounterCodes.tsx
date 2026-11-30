import { useState } from 'react';
import { apiRequest } from '@/lib/api';

type Counter = { source: string; store: string; name: string; active: boolean };
export default function RevenueCounterCodes() {
  const [counters, setCounters] = useState<Counter[]>([]);
  const [selected, setSelected] = useState('');
  const [custom, setCustom] = useState('');
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const [opened, setOpened] = useState(false);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const key = (item: Counter) => `${item.source}:${item.store}`;
  const counter = counters.find(item => key(item) === selected);
  async function load() {
    setBusy(true); setError('');
    try {
      const result = await apiRequest<{ scopes: Counter[] }>('/revenue-access-code.php');
      setCounters(result.scopes); setSelected(previous => previous || (result.scopes[0] ? key(result.scopes[0]) : '')); setOpened(true);
    } catch (e) { setError(e instanceof Error ? e.message : 'Chưa tải được danh sách quầy.'); }
    finally { setBusy(false); }
  }
  async function save(action?: 'revoke', customCode?: string) {
    if (!counter || busy) return;
    setBusy(true); setError(''); setMessage(''); setCode('');
    try {
      const result = await apiRequest<{ code?: string }>('/revenue-access-code.php', {
        method: 'POST', body: JSON.stringify({ scope: { source: counter.source, store: counter.store }, ...(action ? { action } : {}), ...(customCode === undefined ? {} : { code: customCode }) }),
      });
      setCode(result.code || ''); setCustom('');
      setCounters(items => items.map(item => key(item) === selected ? { ...item, active: action !== 'revoke' } : item));
      setMessage(action === 'revoke' ? `Đã thu hồi mã ${counter.name}. Các thiết bị dùng mã cũ không còn xem được.` : `Đã lưu mã cho ${counter.name}. Mã cũ của quầy đã hết hiệu lực. Hãy sao chép mã để chia sẻ.`);
    } catch (e) { setError(e instanceof Error ? e.message : 'Chưa lưu được mã quầy.'); }
    finally { setBusy(false); }
  }
  return <section aria-label="Mã riêng từng quầy" className="space-y-3 border-t pt-3">
    <h3 className="font-semibold text-slate-900">Mã riêng từng quầy</h3>
    <p className="text-sm text-slate-600">Người nhận nhập mã tại /doanh-thu, chỉ xem được quầy đã chọn và không cần tài khoản. Đổi hoặc thu hồi mã chỉ ảnh hưởng quầy đó.</p>
    {!opened ? <button type="button" disabled={busy} onClick={load} className="min-h-11 rounded-xl border px-4 text-sm font-semibold disabled:opacity-50">{busy ? 'Đang tải…' : 'Quản lý mã từng quầy'}</button> : <>
      <label className="block text-sm font-semibold text-slate-700">Quầy được xem
        <select disabled={busy} value={selected} onChange={e => { setSelected(e.target.value); setCode(''); setCustom(''); setMessage(''); setError(''); }} className="mt-1 min-h-11 w-full rounded-xl border border-slate-300 bg-white px-3">
          {counters.map(item => <option key={key(item)} value={key(item)}>{item.name} · {item.active ? 'Đã có mã' : 'Chưa có mã'}</option>)}
        </select>
      </label>
      <button type="button" disabled={busy || !counter} onClick={() => save()} className="min-h-11 rounded-xl bg-emerald-700 px-4 text-sm font-semibold text-white disabled:opacity-50">Tạo mã ngẫu nhiên cho quầy</button>
      <form onSubmit={e => { e.preventDefault(); void save(undefined, custom); }} className="space-y-2">
        <label className="block text-sm text-slate-700">Hoặc tự đặt mã riêng cho quầy
          <input required minLength={6} maxLength={64} autoComplete="new-password" value={custom} disabled={busy} onChange={e => setCustom(e.target.value)} className="mt-1 min-h-11 w-full rounded-xl border border-slate-300 px-3" />
        </label>
        <button disabled={busy || !counter} className="min-h-11 rounded-xl border px-4 text-sm font-semibold disabled:opacity-50">Lưu mã quầy</button>
      </form>
      <button type="button" disabled={busy || !counter?.active} onClick={() => save('revoke')} className="min-h-11 rounded-xl border border-rose-200 px-4 text-sm font-semibold text-rose-700 disabled:opacity-50">Thu hồi mã quầy</button>
    </>}
    {error && <p role="alert" className="text-sm text-rose-700">{error}</p>}
    <div aria-live="polite" className="space-y-2">
      {message && <p className="text-sm text-emerald-800">{message}</p>}
      {code && <div className="space-y-2 rounded-xl bg-emerald-50 p-3"><p className="text-xs text-slate-600">Mã {counter?.name} · chỉ hiển thị lần này</p><code className="block break-all text-lg font-bold text-emerald-900 select-all">{code}</code><button type="button" onClick={async () => { try { await navigator.clipboard.writeText(code); setMessage('Đã sao chép mã quầy.'); } catch { setMessage('Hãy chọn mã bên trên để sao chép.'); } }} className="min-h-11 rounded-lg border bg-white px-3 text-sm font-semibold">Sao chép mã quầy</button></div>}
    </div>
  </section>;
}
