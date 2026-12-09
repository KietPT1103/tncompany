import { useId, useState } from "react";
import { ArrowLeftRight, Check, CupSoda, Gift, Layers, Plus, Search, Trash2, X } from "lucide-react";
import { Button } from "@/components/ui/Button";
import { normalizeSearchText } from "@/lib/utils";
import { allocateDiscoGifts, type DiscoGiftChoice } from "./discoGiftPromotion";

type Drink = { id: string; name: string; price: number };
type Props = {
  purchases: Array<Drink & { quantity: number }>;
  catalog: Drink[];
  gifts: Array<DiscoGiftChoice & { item: Drink }>;
  onChange: (choices: DiscoGiftChoice[]) => void;
};

const money = new Intl.NumberFormat("vi-VN");

function GiftDrinkSelector({ catalog, quantity, giftLimit, replacementLimit, onClose, onApply }: {
  catalog: Drink[];
  quantity: number;
  giftLimit?: (drink: Drink) => number;
  replacementLimit?: (drink: Drink) => number;
  onClose: () => void;
  onApply: (quantity: number, drinkId: string) => void;
}) {
  const groupId = useId();
  const [search, setSearch] = useState("");
  const [selectedId, setSelectedId] = useState("");
  const [requestedQuantity, setRequestedQuantity] = useState("1");
  const selected = catalog.find(drink => drink.id === selectedId);
  const allowedQuantity = selected ? giftLimit?.(selected) ?? quantity : 0;
  const allowedReplacement = selected ? replacementLimit?.(selected) ?? 0 : 0;
  const drinkLimit = giftLimit ?? replacementLimit;
  const amount = Number(requestedQuantity);
  const canAdd = Number.isSafeInteger(amount) && amount >= 1 && amount <= allowedQuantity;
  const exceedsLimit = Boolean(selected) && amount > allowedQuantity;
  const quantityErrorId = `${groupId}-quantity-error`;
  const query = normalizeSearchText(search);
  const results = catalog.filter(drink => drink.id === selectedId || normalizeSearchText(drink.name).includes(query));

  return (
    <div className="space-y-3 rounded-lg border border-sky-200 bg-white p-3">
      <div className="flex items-start justify-between gap-2">
        <div>
          <h4 id={groupId} className="text-sm font-semibold text-slate-900">Chọn món tặng</h4>
          <p className="mt-0.5 text-xs text-slate-600">
            {giftLimit ? `Còn ${quantity} ly tặng trong đơn` : `Đang chọn để đổi ${quantity} ly tặng`}
          </p>
        </div>
        <Button type="button" variant="ghost" size="sm" aria-label="Đóng phần chọn món tặng" className="w-9 shrink-0 px-0 text-slate-600" onClick={onClose}>
          <X className="h-4 w-4" aria-hidden="true" />
        </Button>
      </div>
      <label className="relative block">
        <span className="sr-only">Tìm món tặng</span>
        <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-500" aria-hidden="true" />
        <input
          type="search"
          value={search}
          onChange={event => setSearch(event.target.value)}
          placeholder="Tìm tên món..."
          className="h-10 w-full rounded-md border border-slate-300 bg-slate-50 pl-9 pr-3 text-base text-slate-900 placeholder:text-slate-500 focus-visible:outline-sky-600"
        />
      </label>
      <div role="radiogroup" aria-labelledby={groupId} className="admin-list-scrollbar pos-cart-scrollbar max-h-44 space-y-1 overflow-y-auto pr-1">
        {results.map(drink => (
          <label key={drink.id} className="relative block cursor-pointer">
            <input type="radio" name={groupId} checked={selectedId === drink.id} onChange={() => {
              setSelectedId(drink.id);
              setRequestedQuantity("1");
            }} className="peer sr-only" />
            <span className="flex min-h-10 items-center gap-2 rounded-md border border-transparent px-2 py-1.5 text-sm text-slate-900 hover:bg-slate-50 peer-checked:border-sky-200 peer-checked:bg-sky-50 peer-focus-visible:ring-2 peer-focus-visible:ring-inset peer-focus-visible:ring-sky-600">
              <span className="min-w-0 flex-1 break-words">
                {drink.name}
                {drinkLimit && <span className="block text-xs text-slate-600">Tối đa {drinkLimit(drink)} ly</span>}
              </span>
              <span className="whitespace-nowrap tabular-nums text-slate-600">{money.format(drink.price)} đ</span>
              <span className="w-4 shrink-0 text-sky-700">{selectedId === drink.id && <Check className="h-4 w-4" aria-hidden="true" />}</span>
            </span>
          </label>
        ))}
        {results.length === 0 && <p className="p-2 text-sm text-slate-600">Không tìm thấy món phù hợp.</p>}
      </div>
      {giftLimit ? (
        <div className="flex flex-wrap items-end gap-2 border-t border-slate-200 pt-3">
          <label className="flex-1 basis-28 text-sm font-medium text-slate-700">
            {selected ? `Số ly (tối đa ${allowedQuantity})` : "Số ly"}
            <input
              type="number" inputMode="numeric" min={1} max={allowedQuantity || 1} step={1}
              disabled={!selected} value={requestedQuantity}
              aria-invalid={exceedsLimit}
              aria-describedby={exceedsLimit ? quantityErrorId : undefined}
              onChange={event => setRequestedQuantity(event.target.value)}
              className="mt-1 block h-11 w-full rounded-md border border-slate-300 px-3 text-base disabled:bg-slate-100"
            />
          </label>
          <Button
            type="button" disabled={!canAdd}
            className="h-11 flex-auto gap-2 whitespace-nowrap bg-sky-700 text-white hover:bg-sky-800"
            onClick={() => selected && canAdd && onApply(amount, selected.id)}
          >
            <Plus className="h-4 w-4" aria-hidden="true" />
            Thêm ly tặng
          </Button>
          {exceedsLimit && (
            <p id={quantityErrorId} role="status" className="basis-full text-sm text-rose-700">
              Món này chỉ thêm được {allowedQuantity} ly. Giảm số lượng hoặc chọn món có hạn mức cao hơn.
            </p>
          )}
        </div>
      ) : (
      <div className="flex flex-wrap gap-2 border-t border-slate-200 pt-3">
        <Button
          type="button"
          disabled={allowedReplacement < 1}
          className="h-11 flex-auto gap-2 whitespace-nowrap rounded-lg bg-sky-700 px-3 text-sm font-semibold text-white hover:bg-sky-800"
          onClick={() => selected && onApply(1, selected.id)}
        >
          <CupSoda className="h-4 w-4 shrink-0" aria-hidden="true" />
          Đổi 1 ly
        </Button>
        {quantity > 1 && (
          <Button
            type="button"
            variant="outline"
            disabled={allowedReplacement < quantity}
            className="h-11 flex-auto gap-2 whitespace-nowrap rounded-lg border-sky-300 bg-sky-50 px-3 text-sm font-semibold text-sky-900 hover:border-sky-500 hover:bg-sky-100 hover:text-sky-950"
            onClick={() => selected && onApply(quantity, selected.id)}
          >
            <Layers className="h-4 w-4 shrink-0" aria-hidden="true" />
            Đổi cả {quantity} ly
          </Button>
        )}
      </div>
      )}
    </div>
  );
}

export function DiscoGiftPicker({ purchases, catalog, gifts, onChange }: Props) {
  const [editing, setEditing] = useState<string | null>(null);
  const [isAdding, setIsAdding] = useState(false);
  const choices = gifts.map(({ purchaseId, giftId, quantity }) => ({ purchaseId, giftId, quantity }));
  const remainingById = new Map(purchases.map(item => [item.id, item.quantity]));
  for (const gift of gifts) {
    remainingById.set(gift.purchaseId, (remainingById.get(gift.purchaseId) ?? 0) - gift.quantity);
  }

  const groupedGifts = new Map<string, Drink & { quantity: number }>();
  for (const { item, quantity } of gifts) {
    const group = groupedGifts.get(item.id);
    if (group) group.quantity += quantity;
    else groupedGifts.set(item.id, { ...item, quantity });
  }
  const giftRows = [...groupedGifts.values()];
  const selectedCount = giftRows.reduce((sum, gift) => sum + gift.quantity, 0);
  const entitledCount = purchases.reduce((sum, item) => sum + item.quantity, 0);
  const remainingCount = entitledCount - selectedCount;
  const allocation = isAdding ? allocateDiscoGifts(purchases, giftRows) : null;
  const giftLimit = (drink: Drink) => (allocation?.remaining ?? []).reduce(
    (sum, purchase) => sum + (purchase.price >= drink.price ? purchase.quantity : 0), 0,
  );

  const addSameDrinks = () => {
    const additions = purchases.flatMap(item => {
      const quantity = remainingById.get(item.id) ?? 0;
      return quantity > 0 ? [{ purchaseId: item.id, giftId: item.id, quantity }] : [];
    });
    setIsAdding(false);
    onChange([...choices, ...additions]);
  };

  const changeGift = (giftId: string, quantity: number, replacement?: Drink) => {
    const next = giftRows.map(gift => gift.id === giftId ? { ...gift, quantity: gift.quantity - quantity } : gift);
    if (replacement) next.push({ ...replacement, quantity });
    const updated = allocateDiscoGifts(purchases, next.filter(gift => gift.quantity > 0));
    if (!updated) return;
    setEditing(null);
    onChange(updated.choices);
  };

  return (
    <section aria-label="Mua 1 tặng 1" className="space-y-2.5 rounded-lg border border-emerald-800 bg-white px-3 py-2.5">
      <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
        <h3 className="flex items-center gap-2 text-sm font-semibold text-emerald-950">
          <Gift className="h-4 w-4 text-emerald-700" aria-hidden="true" />
          Mua 1 tặng 1
        </h3>
        <span role="status" className="flex items-center gap-1.5 whitespace-nowrap text-xs font-medium tabular-nums text-emerald-800">
          {remainingCount === 0 && <Check className="h-4 w-4" aria-hidden="true" />}
          {selectedCount}/{entitledCount} ly tặng
        </span>
      </div>

      {remainingCount > 0 && (
        <div className="flex flex-wrap gap-2">
          <Button
            type="button"
            onClick={addSameDrinks}
            aria-label={`Thêm ${remainingCount} ly tặng cùng món`}
            className="h-10 flex-auto gap-1.5 whitespace-nowrap rounded-lg bg-emerald-800 px-2.5 text-sm font-semibold text-white shadow-none hover:bg-emerald-900"
          >
            <Plus className="h-4 w-4 shrink-0" aria-hidden="true" />
            Tặng cùng món
          </Button>
          <Button
            type="button" variant="outline" aria-expanded={isAdding}
            className="h-10 flex-auto whitespace-nowrap rounded-lg border-sky-400 bg-white px-2.5 text-sm font-semibold text-sky-900 shadow-none hover:bg-sky-50 hover:text-sky-950 aria-expanded:border-sky-700"
            onClick={() => {
              setEditing(null);
              setIsAdding(!isAdding);
            }}
          >
            Chọn món tặng
          </Button>
        </div>
      )}

      {allocation && remainingCount > 0 && (
        <GiftDrinkSelector
          key={selectedCount}
          catalog={catalog.filter(drink => giftLimit(drink) > 0)}
          quantity={remainingCount}
          giftLimit={giftLimit}
          onClose={() => setIsAdding(false)}
          onApply={(quantity, giftId) => {
            const drink = catalog.find(item => item.id === giftId);
            if (!drink) return;
            const added = allocateDiscoGifts(allocation.remaining, [{ ...drink, quantity }]);
            if (!added) return;
            if (quantity === remainingCount) setIsAdding(false);
            onChange([...allocation.choices, ...added.choices]);
          }}
        />
      )}

      {giftRows.length > 0 && (
        <ul className="divide-y divide-emerald-200/80 border-t border-emerald-200/80">
          {giftRows.map(gift => {
            const otherGifts = giftRows.filter(item => item.id !== gift.id);
            const remaining = allocateDiscoGifts(purchases, otherGifts)?.remaining ?? [];
            const replacementLimit = (drink: Drink) => Math.min(gift.quantity, remaining.reduce(
              (count, purchase) => count + (purchase.price >= drink.price ? purchase.quantity : 0), 0,
            ));
            const alternatives = catalog.filter(drink => drink.id !== gift.id && replacementLimit(drink) > 0);
            const activeEdit = editing === gift.id;

            return (
              <li key={gift.id} className="space-y-2 py-2 last:pb-0">
                <div className="flex flex-wrap items-center justify-between gap-x-2 gap-y-1">
                  <p className="min-w-0 break-words text-sm font-medium text-slate-900">
                    <span className="mr-1 text-emerald-800">{gift.quantity} ×</span> {gift.name}
                    <span className="ml-2 whitespace-nowrap text-emerald-800">0 đ</span>
                  </p>
                  <div className="flex shrink-0 items-center gap-1">
                    {alternatives.length > 0 && (
                      <Button
                        type="button" size="sm" aria-expanded={Boolean(activeEdit)}
                        aria-label={`Đổi món tặng ${gift.name}`}
                        className="min-h-10 gap-2 bg-sky-700 px-3 text-sm font-semibold text-white hover:bg-sky-800 aria-expanded:bg-sky-900"
                        onClick={() => {
                          setIsAdding(false);
                          setEditing(activeEdit ? null : gift.id);
                        }}
                      >
                        <ArrowLeftRight className="h-4 w-4" aria-hidden="true" />
                        Đổi món
                      </Button>
                    )}
                    <Button
                      type="button" variant="outline" size="sm" className="h-10 w-10 border-rose-200 bg-white px-0 text-rose-700 hover:bg-rose-50 hover:text-rose-800"
                      aria-label={`Bỏ một ly tặng ${gift.name}`} title="Bỏ 1 ly"
                      onClick={() => changeGift(gift.id, 1)}
                    >
                      <Trash2 className="h-4 w-4" aria-hidden="true" />
                    </Button>
                  </div>
                </div>
                {activeEdit && alternatives.length > 0 && (
                  <GiftDrinkSelector
                    catalog={alternatives}
                    replacementLimit={replacementLimit}
                    quantity={gift.quantity}
                    onClose={() => setEditing(null)}
                    onApply={(quantity, drinkId) => {
                      const replacement = alternatives.find(drink => drink.id === drinkId);
                      if (replacement && quantity <= replacementLimit(replacement)) changeGift(gift.id, quantity, replacement);
                    }}
                  />
                )}
              </li>
            );
          })}
        </ul>
      )}
    </section>
  );
}
