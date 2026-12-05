export type DailyProductReport = { date: string; items: Array<{ code: string; name: string; quantity: number }> };
const escape = (value: string) => value.replace(/[&<>"']/g, character => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[character]!);

export function dailyProductReportHtml(report?: DailyProductReport | null): string {
  if (!report?.items.length) return '';
  return `<div class="section"><h2 class="section-title">Số lượng bán trong ngày</h2>
    <p>${escape(report.date.split('-').reverse().join('/'))} · Tính đến lúc kết ca</p>
    <table>${report.items.map(item => `<tr><td>${escape(item.name)}</td><td class="right">${Number(item.quantity).toLocaleString('vi-VN', { maximumFractionDigits: 3 })}</td></tr>`).join('')}</table></div>`;
}
