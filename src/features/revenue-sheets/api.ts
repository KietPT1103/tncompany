import { apiRequest } from "@/lib/api";

export type RevenueSheetConfig = { url: string; spreadsheetId?: string; tab: string; month: string };
export type RevenueSheetDay = { date: string; ready: boolean; values: number[]; status: "pending" | "waiting" | "synced" | "error"; error: string | null; syncedAt: string | null; unassignedBills?: number; unassignedVouchers?: number; cleared?: boolean; reconciledWithoutShift?: boolean };
export type RevenueSheetState = { config: RevenueSheetConfig | null; enabled: boolean; days: RevenueSheetDay[]; serviceEmail?: string | null };

export function revenueSheetRequest(storeId: string, month: string, body?: object) {
  return apiRequest<RevenueSheetState>(`/revenue-sheets.php?${new URLSearchParams({ storeId, month })}`, body ? {
    method: "POST", body: JSON.stringify(body), timeoutMs: 150000,
  } : undefined);
}
