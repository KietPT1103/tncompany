import { apiRequest } from "@/lib/api";

export type SheetConfig = { url: string; tab: string; prefix: string; columns: Record<string, string> };
export type Comparison = { key: string; code: string; name: string; row: number | null; status: string; hours: number; weekend: number; webTotal: number; sheetTotal?: number; difference?: number; advance?: number; net?: number };
export type PublicationState = { config: SheetConfig | null; publishedAt: string | null; serviceEmail: string | null; reconciliation: { items: Comparison[]; syncedAt: string } | null };
export const publicationGet = (id: string) => apiRequest<PublicationState>(`/payroll-publication.php?id=${encodeURIComponent(id)}`);
export const publicationAction = <T = any>(id: string, action: string, values = {}) => apiRequest<T>(`/payroll-publication.php?id=${encodeURIComponent(id)}`, { method: "POST", body: JSON.stringify({ action, ...values }), timeoutMs: 120000 });
export type LookupCatalog = { stores: { id: string; name: string }[]; periods: { id: string; storeId: string; name: string; startDate: string; endDate: string }[] };
export type Payslip = { period: { name: string; startDate: string; endDate: string }; publishedAt: string; entry: { code: string; name: string; role: string; hours: number; hourlyRate: number; multiplier: number; basePay: number; weekendHours: number; weekendRate: number; weekendBonus: number; attendanceBonus: number; allowances: { name: string; amount: number }[]; deductions: { date: string; reason: string; amount: number }[]; total: number; advance: number | null; net: number | null; note: string; shifts: { date: string; inTime: string; outTime: string; hours: number; hourlyRateOverride?: number; isValid: boolean; isWeekend: boolean }[] } };
export const lookupCatalog = () => apiRequest<LookupCatalog>("/payroll-lookup.php");
export const lookupPayslip = (values: { storeId: string; periodId: string; code: string; confirmCode: string }) => apiRequest<Payslip>("/payroll-lookup.php", { method: "POST", body: JSON.stringify(values) });
