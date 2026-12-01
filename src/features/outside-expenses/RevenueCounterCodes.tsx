import { useState } from 'react';
import { apiRequest } from '@/lib/api';

type Counter = { source: string; store: string; name: string; active: boolean };
export default function RevenueCounterCodes() {
  const [counters, setCounters] = useState<Counter[]>([]);
  const [selected, setSelected] = useState('');
  const [link, setLink] = useState('');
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
  async function save(action: 'link' | 'revoke' = 'link') {
    if (!counter || busy) return;
    setBusy(true); setError(''); setMessage(''); setLink('');
    try {
      const result = await apiRequest<{ path?: string }>('/revenue-access-code.php', {
        method: 'POST', body: JSON.stringify({ scope: { source: counter.source, store: counter.store }, action }),
      });
      setLink(result.path ? new URL(result.path, window.location.origin).href : '');
      setCounters(items => items.map(item => key(item) === selected ? { ...item, active: action !== 'revoke' } : item));
      setMessage(action === 'revoke' ? `Đã thu hồi quyền xem ${counter.name}. Link và mã cũ của quầy không còn dùng được.` : `Đã tạo link cho ${counter.name}. Link và mã cũ của quầy đã hết hiệu lực. Hãy sao chép link để chia sẻ.`);
    } catch (e) { setError(e instanceof Error ? e.message : 'Chưa cập nhật được link quầy.'); }
    finally { setBusy(false); }
  }
  return <section aria-label="Link riêng từng quầy" className="space-y-3 border-t pt-3">
    <h3 className="font-semibold text-slate-900">Link riêng từng quầy</h3>
    <p className="text-sm text-slate-600">Chọn quầy rồi tạo link. Người nhận mở link là xem được đúng quầy đã chọn, không cần nhập mã hay đăng nhập. Người có link có thể chia sẻ tiếp. Tạo lại hoặc thu hồi link chỉ ảnh hưởng quầy đó.</p>
    {!opened ? <button type="button" disabled={busy} onClick={load} className="min-h-11 rounded-xl border px-4 text-sm font-semibold disabled:opacity-50">{busy ? 'Đang tải…' : 'Quản lý link từng quầy'}</button> : <>
      <label className="block text-sm font-semibold text-slate-700">Quầy được xem
        <select disabled={busy} value={selected} onChange={e => { setSelected(e.target.value); setLink(''); setMessage(''); setError(''); }} className="mt-1 min-h-11 w-full rounded-xl border border-slate-300 bg-white px-3">
          {counters.map(item => <option key={key(item)} value={key(item)}>{item.name} · {item.active ? 'Đã chia sẻ' : 'Chưa chia sẻ'}</option>)}
        </select>
      </label>
      <button type="button" disabled={busy || !counter} onClick={() => save()} className="min-h-11 rounded-xl bg-emerald-700 px-4 text-sm font-semibold text-white disabled:opacity-50">Tạo link cho quầy</button>
      <button type="button" disabled={busy || !counter?.active} onClick={() => save('revoke')} className="min-h-11 rounded-xl border border-rose-200 px-4 text-sm font-semibold text-rose-700 disabled:opacity-50">Thu hồi link quầy</button>
    </>}
    {error && <p role="alert" className="text-sm text-rose-700">{error}</p>}
    <div aria-live="polite" className="space-y-2">
      {message && <p className="text-sm text-emerald-800">{message}</p>}
      {link && <div className="space-y-2 rounded-xl bg-emerald-50 p-3"><p className="text-xs text-slate-600">Link {counter?.name} · hãy sao chép trước khi tải lại trang</p><a data-revenue-counter-link href={link} rel="noreferrer" className="block break-all font-semibold text-emerald-900 underline select-all">{link}</a><button type="button" onClick={async () => { try { await navigator.clipboard.writeText(link); setMessage('Đã sao chép link quầy.'); } catch { setMessage('Hãy chọn link bên trên để sao chép.'); } }} className="min-h-11 rounded-lg border bg-white px-3 text-sm font-semibold">Sao chép link quầy</button></div>}
    </div>
  </section>;
}
