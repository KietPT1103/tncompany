import assert from 'node:assert/strict';
import test from 'node:test';
import { parseKiotVietBasicCatalog, parseSellingMenu } from '../src/lib/kiotVietBasicCatalog.ts';

test('both imports read the product export and only the selling menu takes category and status', () => {
  const rows = [
    ['Mã sản phẩm', 'Tên sản phẩm', 'Danh mục', 'Đơn vị', 'Giá bán', 'Giá vốn', 'Tồn kho', 'Đang bán', 'Mô tả'],
    ['SP1', 'Cà phê', 'Đồ uống', 'Ly', 35000, 9000, 4, 'Có', ''],
    ['SP2', 'Nước lọc', 'Nước', '', 0, 1000, 1, 'Không', ''],
  ];
  const basics = [
    { product_code: 'SP1', product_name: 'Cà phê', price: 35000 },
    { product_code: 'SP2', product_name: 'Nước lọc', price: 0 },
  ];
  assert.deepEqual(parseKiotVietBasicCatalog(rows), basics);
  assert.deepEqual(parseSellingMenu(rows), [
    { ...basics[0], category: 'Đồ uống', isSelling: true },
    { ...basics[1], category: 'Nước', isSelling: false },
  ]);
});

test('selling menu keeps legacy headers, reordered columns and both selling flags', () => {
  const rows = [
    ['Danh sách mã món'],
    ['Giá bán (VND)', 'Mã món (*)', 'NHÓM MÓN', 'Tên món', 'Đang kinh doanh', 'Cho phép bán'],
    ['35,000', 'A', 'Trà', 'Trà đào', 1, 0],
    [20000, 'B', 'Trà', 'Trà đá', 'Ngừng kinh doanh', 'Có'],
    [30000, 'C', 'Trà', 'Trà sữa', true, true],
  ];
  assert.deepEqual(parseSellingMenu(rows), [
    { product_code: 'A', product_name: 'Trà đào', price: 35000, category: 'Trà', isSelling: false },
    { product_code: 'B', product_name: 'Trà đá', price: 20000, category: 'Trà', isSelling: false },
    { product_code: 'C', product_name: 'Trà sữa', price: 30000, category: 'Trà', isSelling: true },
  ]);
});

test('selling menu requires the selling price and defaults missing optional columns', () => {
  assert.throws(() => parseSellingMenu([['Mã sản phẩm', 'Tên sản phẩm', 'Giá vốn']]), /Giá bán/);
  assert.throws(() => parseSellingMenu([['Mã món', 'Tên món', 'Giá bán']]), /hợp lệ/);
  assert.deepEqual(parseSellingMenu([['Ten san pham', 'Gia ban', 'Ma san pham'], ['Kem', 12000, '001']]), [
    { product_code: '001', product_name: 'Kem', price: 12000, category: '', isSelling: true },
  ]);
});

test('reads the requested fields while ignoring unrelated metadata', () => {
  assert.deepEqual(parseKiotVietBasicCatalog([['Export'],['Giá vốn','Mã món','Tên món','Giá bán','Cho phép bán'],[10,'SP001','Món A',89000,0],[20,'COMBO1','Combo',0,0]]),[
    {product_code:'SP001',product_name:'Món A',price:89000},
    {product_code:'COMBO1',product_name:'Combo',price:0},
  ]);
});
test('parses numbers and common Vietnamese or English currency strings', () => {
  for (const [input, expected] of [['89.000',89000],['89,000',89000],['89.000,50',89000.5],['89,000.50',89000.5],['89000 đ',89000],['0',0]]) {
    assert.equal(parseKiotVietBasicCatalog([['Mã món','Tên món','Giá bán'],['SP1','A',input]])[0].price,expected);
  }
});
test('rejects invalid prices, duplicate codes and incomplete rows instead of skipping them', () => {
  const h=['Mã món','Tên món','Giá bán'];
  for (const price of ['',null,-1,Infinity,'abc']) assert.throws(()=>parseKiotVietBasicCatalog([h,['SP1','A',price]]));
  assert.throws(()=>parseKiotVietBasicCatalog([h,['SP1','A',10],['sp1','B',20]]),/trùng/);
  assert.throws(()=>parseKiotVietBasicCatalog([h,['SP1','',10]]));
  assert.throws(()=>parseKiotVietBasicCatalog([['Tên món','Giá bán'],['A',10]]));
});
