import assert from 'node:assert/strict';
import test from 'node:test';
import { supportsCashierShifts, parseOpeningCash } from './cashierShiftPolicy.ts';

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
