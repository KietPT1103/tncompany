import assert from "node:assert/strict";
import test from "node:test";
import { allocateDiscoGifts, getDiscoGiftLines, isDiscoOne } from "./discoGiftPromotion.ts";

const paid = { id: "coldbrew", name: "Coldbrew", price: 35000, category: "Cold brew", quantity: 4 };
const tea = { id: "tea", name: "Trà", price: 25000, category: "Trà" };
const premium = { ...tea, id: "premium", price: 40000 };
const catalog = [paid, tea, premium];
const choice = { purchaseId: paid.id, giftId: tea.id, quantity: 4 };

test("the offer belongs to Disco 1", () => {
  assert.equal(isDiscoOne("store_dynamic", "Disco 1"), true);
  assert.equal(isDiscoOne("disco_1"), true);
  assert.equal(isDiscoOne("disco_10", "Disco 2"), false);
});

test("four paid cups earn four equal or cheaper cups", () => {
  const gifts = getDiscoGiftLines([paid], catalog, [{ ...choice, giftId: premium.id }, choice, choice]);
  assert.deepEqual(gifts, [{ ...choice, item: tea }]);
  assert.equal(getDiscoGiftLines([paid], catalog, [{ ...choice, giftId: paid.id }])[0].quantity, 4);
});

test("removing paid cups removes the corresponding gift allowance", () => {
  assert.equal(getDiscoGiftLines([{ ...paid, quantity: 1 }], catalog, [choice])[0].quantity, 1);
  assert.deepEqual(getDiscoGiftLines([], catalog, [choice]), []);
});

test("mixed-price purchases share a gift allowance while keeping each price match valid", () => {
  const purchases = [{ ...paid, quantity: 1 }, { ...tea, quantity: 4 }];
  assert.deepEqual(allocateDiscoGifts(purchases, [{ ...tea, quantity: 5 }])?.choices, [
    { purchaseId: tea.id, giftId: tea.id, quantity: 4 },
    { purchaseId: paid.id, giftId: tea.id, quantity: 1 },
  ]);
  assert.equal(allocateDiscoGifts(purchases, [{ ...paid, quantity: 2 }]), null);
  const first = allocateDiscoGifts(purchases, [{ ...tea, quantity: 4 }]);
  assert.deepEqual(allocateDiscoGifts(first!.remaining, [{ ...paid, quantity: 1 }])?.choices, [
    { purchaseId: paid.id, giftId: paid.id, quantity: 1 },
  ]);
});
