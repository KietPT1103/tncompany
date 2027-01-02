import { useId, useRef, useState, type ChangeEvent } from "react";
import { Select } from "@base-ui/react/select";
import { Check, ChevronDown } from "lucide-react";
import { cn } from "@/lib/utils";

const presets = [17_000, 22_000];
const money = new Intl.NumberFormat("vi-VN");

export function hasShiftRatePresets(storeName: string) {
  const name = storeName.normalize().trim().toLowerCase().replace(/^quầy\s+/, "");
  return /^(bậu|c[aà]\s*go|la\s*c[aà])$/.test(name);
}

type Props = {
  value?: number;
  defaultRate: number;
  onChange: (digits: string) => void;
  showPresets: boolean;
  compact?: boolean;
};

export function ShiftRateField({ value, defaultRate, onChange, showPresets, compact }: Props) {
  const id = useId();
  const fieldRef = useRef<HTMLDivElement>(null);
  const [menuBoundary, setMenuBoundary] = useState<Element>();
  const format = (rate: number) => showPresets ? money.format(rate) : String(rate);
  const placeholder = defaultRate ? format(defaultRate) : compact ? "Mặc định" : "Dùng mức mặc định";

  function handleInput({ currentTarget: input }: ChangeEvent<HTMLInputElement>) {
    if (!showPresets) return onChange(input.value);
    const raw = input.value;
    const digits = raw.replace(/\D/g, "");
    const amount = Number(digits);
    if (!Number.isSafeInteger(amount)) return;

    // Keep the caret next to the same digits when a thousands separator moves.
    const trailing = raw.slice(input.selectionStart ?? raw.length).replace(/\D/g, "").length;
    input.value = digits ? money.format(amount) : "";
    let caret = input.value.length;
    for (let left = trailing; left > 0 && caret > 0; ) {
      if (input.value[--caret] !== ".") left--;
    }
    input.setSelectionRange(caret, caret);
    onChange(digits);
  }

  return (
    <div className={compact ? "mt-2" : "mt-3 rounded-md bg-slate-50 p-2.5"}>
      <label htmlFor={id} className={compact ? "text-[11px] font-medium text-slate-500" : "text-xs font-medium text-slate-600"}>
        {compact ? "Đơn giá riêng" : "Đơn giá riêng của ca"}
      </label>
      <div className={cn("flex items-center", compact ? "mt-1 gap-1" : "mt-1.5 gap-2")}>
        <div ref={fieldRef} className={cn(
          "flex items-stretch rounded-md border border-slate-300 bg-white focus-within:border-emerald-600 focus-within:ring-1 focus-within:ring-emerald-600",
          compact ? "h-8 w-[105px] text-xs" : "h-10 min-w-0 flex-1 text-sm",
        )}>
          <input
            id={id}
            type={showPresets ? "text" : "number"}
            inputMode={showPresets ? "numeric" : undefined}
            min={showPresets ? undefined : 0}
            step={showPresets ? undefined : 1000}
            value={value == null ? "" : format(value)}
            placeholder={placeholder}
            onChange={handleInput}
            className={cn("min-w-0 flex-1 bg-transparent text-right tabular-nums outline-none", compact ? "px-2" : "px-3", showPresets && "font-medium text-slate-900 caret-emerald-700 placeholder:text-slate-500")}
          />
          {showPresets && (
            <Select.Root
              modal={false}
              onOpenChange={open => {
                if (open) setMenuBoundary(fieldRef.current?.closest('[role="dialog"]') ?? undefined);
              }}
              value={value != null && presets.includes(value) ? value : null}
              onValueChange={rate => rate != null && onChange(String(rate))}
            >
              <Select.Trigger
                aria-label="Chọn nhanh đơn giá riêng (đ/giờ)"
                className={cn(
                  "group grid place-items-center rounded-r-md border-l border-slate-200 text-emerald-700 outline-none hover:bg-emerald-50 focus-visible:bg-emerald-50 data-[popup-open]:bg-emerald-50",
                  compact ? "w-8" : "w-11",
                )}
              >
                <ChevronDown aria-hidden className="h-4 w-4 group-data-[popup-open]:rotate-180" />
              </Select.Trigger>
              <Select.Portal>
                <Select.Positioner
                  anchor={fieldRef}
                  alignItemWithTrigger={false}
                  align="start"
                  sideOffset={5}
                  collisionBoundary={menuBoundary}
                  collisionPadding={{ top: 60, bottom: 68, left: 8, right: 8 }}
                  className="z-[120] w-[var(--anchor-width)]"
                >
                  <Select.Popup className="rounded-lg bg-white p-1 text-sm text-slate-800 shadow-[0_6px_20px_rgba(15,23,42,0.16)] outline-none">
                    {presets.map(rate => (
                      <Select.Item
                        key={rate}
                        value={rate}
                        className={cn(
                          "flex cursor-pointer select-none items-center justify-between rounded-md px-2 font-medium tabular-nums outline-none data-[highlighted]:bg-slate-100 data-[selected]:bg-emerald-50 data-[selected]:text-emerald-800",
                          compact ? "h-9" : "h-11",
                        )}
                      >
                        <Select.ItemText>{money.format(rate)}</Select.ItemText>
                        <Select.ItemIndicator><Check aria-hidden className="h-4 w-4" /></Select.ItemIndicator>
                      </Select.Item>
                    ))}
                  </Select.Popup>
                </Select.Positioner>
              </Select.Portal>
            </Select.Root>
          )}
        </div>
        <span className={compact ? "text-[11px] text-slate-500" : "shrink-0 text-sm text-slate-500"}>
          {compact ? "đ/h" : "đ/giờ"}
        </span>
      </div>
      {!compact && (
        <span className="mt-1 block text-[11px] text-slate-500">
          Để trống để dùng mức mặc định{defaultRate ? ` ${money.format(defaultRate)} đ/giờ` : ""}.
        </span>
      )}
    </div>
  );
}
