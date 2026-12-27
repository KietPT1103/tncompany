export type BasicCatalogItem = { product_code: string; product_name: string; price: number };
type SellingMenuItem = BasicCatalogItem & { category: string; isSelling: boolean };

function normalizeHeader(value: unknown) {
  return String(value ?? "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").replace(/[đĐ]/g, "d").trim().toLowerCase();
}

function parsePrice(value: unknown): number {
  if (typeof value === "number") return value;
  if (typeof value !== "string") return NaN;
  const text = value.trim().replace(/\s|₫|đ|vnd/gi, "");
  if (/^\d+$/.test(text)) return Number(text);
  if (/^\d{1,3}([.,])\d{3}(?:\1\d{3})*$/.test(text)) return Number(text.replace(/[.,]/g, ""));
  if (/^\d+[.,]\d{1,2}$/.test(text)) return Number(text.replace(",", "."));
  if (/^\d{1,3}(?:\.\d{3})+,\d{1,2}$/.test(text)) return Number(text.replace(/\./g, "").replace(",", "."));
  if (/^\d{1,3}(?:,\d{3})+\.\d{1,2}$/.test(text)) return Number(text.replace(/,/g, ""));
  return NaN;
}

function findCatalogColumns(rows: unknown[][], allowDecoratedHeaders = false) {
  for (const [headerIndex, row] of rows.entries()) {
    const headers = row.map(normalizeHeader);
    const column = (...labels: string[]) => {
      const exact = headers.findIndex((header) => labels.includes(header));
      if (exact >= 0 || !allowDecoratedHeaders) return exact;
      // Older menu files can include units or required-field markers in the header.
      return headers.findIndex((header) => labels.some((label) => header.includes(label)));
    };
    const codeIndex = column("ma mon", "ma san pham");
    const nameIndex = column("ten mon", "ten san pham");
    const priceIndex = column("gia ban");
    if (codeIndex >= 0 && nameIndex >= 0 && priceIndex >= 0) {
      return {
        headerIndex, codeIndex, nameIndex, priceIndex,
        categoryIndex: column("nhom mon", "danh muc"),
        sellingIndex: column("dang kinh doanh", "dang ban"),
        allowedIndex: column("cho phep ban"),
      };
    }
  }
  throw new Error("File phải có các cột Mã sản phẩm, Tên sản phẩm và Giá bán (hoặc Mã món, Tên món và Giá bán).");
}

function sellingFlag(value: unknown) {
  if (typeof value === "number") return value !== 0;
  return !["0", "false", "khong", "no", "ngung kinh doanh"].includes(normalizeHeader(value));
}

export function parseSellingMenu(rows: unknown[][]) {
  const { headerIndex, codeIndex, nameIndex, priceIndex, categoryIndex, sellingIndex, allowedIndex } =
    findCatalogColumns(rows, true);
  const items: SellingMenuItem[] = [];
  for (const row of rows.slice(headerIndex + 1)) {
    const code = String(row[codeIndex] ?? "").trim();
    const name = String(row[nameIndex] ?? "").trim();
    const price = parsePrice(row[priceIndex]);
    if (!code || !name || !Number.isFinite(price)) continue;
    items.push({
      product_code: code,
      product_name: name,
      price,
      category: String(row[categoryIndex] ?? "").trim(),
      isSelling: sellingFlag(row[sellingIndex]) && sellingFlag(row[allowedIndex]),
    });
  }
  if (!items.length) throw new Error("File Excel không có dòng hàng hoá hợp lệ để import.");
  return items;
}

export function parseKiotVietBasicCatalog(rows: unknown[][]): BasicCatalogItem[] {
  const { headerIndex, codeIndex, nameIndex, priceIndex } = findCatalogColumns(rows);
  const seen = new Set<string>();
  const items: BasicCatalogItem[] = [];
  for (let index = headerIndex + 1; index < rows.length; index++) {
    const row = rows[index];
    if (row.every((cell) => cell == null || String(cell).trim() === "")) continue;
    const code = String(row[codeIndex] ?? "").trim(), name = String(row[nameIndex] ?? "").trim();
    const price = parsePrice(row[priceIndex]);
    if (!code || code.length > 100 || /[\x00-\x1f\x7f]/.test(code) || !name || name.length > 255 || !Number.isFinite(price) || price < 0 || price >= 1e13) {
      throw new Error(`Dòng ${index + 1}: mã, tên hoặc giá bán không hợp lệ. Giá 0 được chấp nhận; không để trống giá.`);
    }
    const key = code.toLocaleLowerCase("vi");
    if (seen.has(key)) throw new Error(`Dòng ${index + 1}: mã món trùng ${code}.`);
    seen.add(key);
    items.push({ product_code: code, product_name: name, price: Math.round((price + Number.EPSILON) * 100) / 100 });
  }
  if (!items.length || items.length > 5000) throw new Error("File phải có từ 1 đến 5.000 món.");
  return items;
}
