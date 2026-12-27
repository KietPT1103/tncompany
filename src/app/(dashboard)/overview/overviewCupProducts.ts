import type { Product } from "@/services/products";
import type { Category } from "@/services/categoryService";
import { normalizeSearchText } from "../../../lib/utils.ts";

const normalizeCategory = (value: string) =>
  value.normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase().trim();

const legacyNonDrinkCategoryPrefixes = ["banh", "topping", "do an", "mon an", "thuc an"];

export const showsGiftCups = (storeId: string, storeName: string) =>
  [storeId, storeName].some(value => /^disco[ _-]*[12]$/i.test(value.trim()));

export const getCupProductCodes = (products: Product[], categories: Category[], isDiscoCounter: boolean) => {
  const categoriesById = new Map(categories.map((category) => [category.id, category]));
  const categoriesByName = new Map(
    categories.map((category) => [normalizeCategory(category.name), category]),
  );

  const correctedCodes = new Set<string>();
  const cupCodes = new Set(products.filter((product) => {
    const categoryValue = product.categoryName || product.category || "";
    const category = categoriesById.get(product.category || "")
      || categoriesByName.get(normalizeCategory(categoryValue));
    if (category?.isCupCountConfigured === true) {
      if (isDiscoCounter && category.countsAsCup === true) correctedCodes.add(product.product_code);
      return category.countsAsCup === true;
    }

    const categoryName = normalizeCategory(category?.name || categoryValue);
    if (!categoryName) {
      if (!isDiscoCounter) return false;
      const name = normalizeSearchText(product.product_name);
      if (/^(?:topping|banh|thach|tran chau)(?:\s|$)/.test(name)) return false;
      return normalizeCategory(product.unit || "") === "ly"
        || /^(?:tra|luc tra|hong tra|olong|o long|oolong|cold\s*brew|ca phe|cafe|sinh to|nuoc ep)(?:\s|$)/.test(name);
    }
    return !legacyNonDrinkCategoryPrefixes.some(
      (prefix) => categoryName === prefix || categoryName.startsWith(`${prefix} `),
    );
  }).map((product) => product.product_code));
  return Object.assign(cupCodes, { correctedCodes });
};
