type NaiveDateTimeZone = "UTC" | "Asia/Ho_Chi_Minh";

function parseDateTime(value: string | null | undefined, naiveTimeZone: NaiveDateTimeZone): Date | undefined {
  const raw = value?.trim();
  if (!raw) return undefined;
  const hasZone = /(?:Z|[+-]\d{2}:?\d{2})$/i.test(raw);
  const normalized = hasZone
    ? raw
    : `${raw.replace(" ", "T")}${naiveTimeZone === "UTC" ? "Z" : "+07:00"}`;
  const date = new Date(normalized);
  return Number.isNaN(date.getTime()) ? undefined : date;
}

export function formatVietnamDateTime(
  value: string | null | undefined,
  naiveTimeZone: NaiveDateTimeZone = "UTC",
): string {
  const date = parseDateTime(value, naiveTimeZone);
  return date?.toLocaleString("vi-VN", { timeZone: "Asia/Ho_Chi_Minh" }) ?? "—";
}

export function formatVietnamDate(
  value: string | null | undefined,
  naiveTimeZone: NaiveDateTimeZone = "UTC",
): string {
  const date = parseDateTime(value, naiveTimeZone);
  return date?.toLocaleDateString("vi-VN", { timeZone: "Asia/Ho_Chi_Minh" }) ?? "—";
}

export function formatVietnamTime(
  value: string | null | undefined,
  naiveTimeZone: NaiveDateTimeZone = "UTC",
): string {
  const date = parseDateTime(value, naiveTimeZone);
  return date?.toLocaleTimeString("vi-VN", { timeZone: "Asia/Ho_Chi_Minh" }) ?? "—";
}
