import assert from 'node:assert/strict';
import test from 'node:test';
import { supportsCashierShifts, parseOpeningCash, normalizeOpeningCashInput } from './cashierShiftPolicy.ts';

test('typing past one thousand keeps opening cash valid despite display grouping',()=>{
  for(const takeaway of [true,false]) {
    let input='';
    for(const digit of '1000000') {
      const displayed=input ? Number(input).toLocaleString('vi-VN') : '';
      input=normalizeOpeningCashInput(displayed+digit);
      assert.equal(parseOpeningCash(input,takeaway),Number(input));
    }
    assert.equal(parseOpeningCash(input,takeaway),1000000);
  }
  assert.equal(parseOpeningCash(normalizeOpeningCashInput('1.500.000'),true),1500000);
  assert.equal(parseOpeningCash(normalizeOpeningCashInput(''),true),null);
  assert.equal(parseOpeningCash(normalizeOpeningCashInput('-1000'),true),null);
  assert.equal(parseOpeningCash(normalizeOpeningCashInput('abc'),true),null);
});

test('opening amount preserves explicit zero for takeaway and rejects invalid input',()=>{
  assert.equal(parseOpeningCash('0',true),0);
  assert.equal(parseOpeningCash('0',false),null);
  assert.equal(parseOpeningCash('100.000',false),100000);
  for(const value of ['', ' ', '-1','abc','Infinity','1..2','1000000000000']) assert.equal(parseOpeningCash(value,true),null,value);
});

test('existing stores keep shift behavior without store metadata',()=>{
  for(const id of ['cafe','restaurant','bakery'])assert.equal(supportsCashierShifts(id),true);
  for(const id of ['farm','warehouse','store_other',''])assert.equal(supportsCashierShifts(id),false);
});
test('new takeaway stores get cashier opening and closing shifts',()=>{
  assert.equal(supportsCashierShifts('store_bau',{isTakeAway:true}),true);
  assert.equal(supportsCashierShifts('store_bau',{isTakeAway:false}),false);
  assert.equal(supportsCashierShifts('store_bau'),false);
});
