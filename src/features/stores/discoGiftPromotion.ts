export type DiscoGiftChoice = { purchaseId: string; giftId: string; quantity: number };
type PromotionItem = { id: string; name: string; price: number; category: string };

export const DISCO_GIFT_NOTE = "Ly tặng · Mua 1 tặng 1";

export function allocateDiscoGifts(
  purchases: Array<{ id: string; price: number; quantity: number }>,
  gifts: Array<{ id: string; price: number; quantity: number }>,
) {
  const remaining = purchases.map(item => ({ ...item })).sort((a, b) => a.price - b.price);
  const choices: DiscoGiftChoice[] = [];
  for (const gift of [...gifts].sort((a, b) => b.price - a.price)) {
    let unassigned = gift.quantity;
    for (const purchase of remaining) {
      if (purchase.price < gift.price || purchase.quantity <= 0) continue;
      const quantity = Math.min(unassigned, purchase.quantity);
      choices.push({ purchaseId: purchase.id, giftId: gift.id, quantity });
      purchase.quantity -= quantity;
      unassigned -= quantity;
      if (unassigned === 0) break;
    }
    if (unassigned > 0) return null;
  }
  return { choices, remaining };
}

export function supportsDiscoGifts(storeId: string, name = "") {
  return [storeId, name].some(value => /^disco[ _-]*[12]$/i.test(value.trim()));
}

export function getDiscoGiftLines<T extends PromotionItem>(
  purchases: Array<PromotionItem & { quantity: number }>,
  catalog: T[],
  choices: DiscoGiftChoice[],
) {
  const itemsById = new Map(catalog.map(item => [item.id, item]));
  const purchasesById = new Map(purchases.map(item => [item.id, item]));
  const remaining = new Map(purchases.map(item => [item.id, Math.floor(item.quantity)]));
  const lines: Array<DiscoGiftChoice & { item: T }> = [];
  for (const choice of choices) {
    const purchase = purchasesById.get(choice.purchaseId);
    const listedPurchase = itemsById.get(choice.purchaseId);
    const item = itemsById.get(choice.giftId);
    if (!purchase || !listedPurchase || !item || item.price > Math.min(purchase.price, listedPurchase.price)) continue;
    if (!Number.isSafeInteger(choice.quantity) || choice.quantity <= 0) continue;
    const quantity = Math.min(choice.quantity, remaining.get(purchase.id) ?? 0);
    if (quantity <= 0) continue;
    remaining.set(purchase.id, (remaining.get(purchase.id) ?? 0) - quantity);
    const line = lines.find(gift => gift.purchaseId === purchase.id && gift.giftId === item.id);
    if (line) line.quantity += quantity;
    else lines.push({ ...choice, quantity, item });
  }
  return lines;
}

export function discoGiftReceiptItems<T extends PromotionItem>(gifts: Array<DiscoGiftChoice & { item: T }>) {
  return gifts.map(({ item, quantity, purchaseId }) => ({
    ...item,
    quantity,
    giftForMenuId: purchaseId,
    note: DISCO_GIFT_NOTE,
    basePrice: 0,
    price: 0,
    lineTotal: 0,
    surchargePerUnit: 0,
    surchargeTotal: 0,
  }));
}
