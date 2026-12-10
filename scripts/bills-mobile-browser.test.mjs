import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { mkdtempSync, writeFileSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { spawnSync } from 'node:child_process';

const dir=mkdtempSync(join(tmpdir(),'bills-mobile-'));
writeFileSync(join(dir,'input.css'),'@tailwind base; @tailwind components; @tailwind utilities;');
const css=spawnSync(process.execPath,['node_modules/tailwindcss/lib/cli.js','-i',join(dir,'input.css'),'-o',join(dir,'style.css')],{encoding:'utf8'});
assert.equal(css.status,0,css.stderr);
const mocks={
  'services/posApi.ts': `
    const createdAt = { seconds: Date.now() / 1000 };
    const bills = Array.from({ length: 2001 }, (_, i) => ({
      id: 'STORE1040' + i, storeId: 'cafe', tableNumber: 'T08', status: 'completed',
      paymentMethod: 'cash', total: 25000, items: [], createdAt,
    }));
    const vouchers = Array.from({ length: 2001 }, (_, i) => ({
      id: 'V' + i, code: 'PT' + i, storeId: 'cafe', type: 'income',
      category: 'Thu khác', amount: 1000, createdAt,
    }));
    export async function posRequest(resource, _options, { limit, offset = 0 } = {}) {
      const items = resource === 'bills' ? bills : resource === 'vouchers' ? vouchers : [];
      return { items: items.slice(offset, offset + Math.min(limit ?? 2000, 2000)) };
    }
  `,
  'services/shiftService.ts': `export const getOpenShiftByCashier=async()=>null;`,
  'context/AuthContext.tsx': `export const useAuth=()=>({role:'admin',user:{uid:'admin',role:'admin'}});`,
  'context/StoreContext.tsx': `export const useStore=()=>({storeId:'cafe'});`,
  'components/RoleGuard.tsx': `export default function Guard({children}){return children;}`,
  'components/ShiftManagement.tsx': `export default function Shift(){return null;}`,
  'app/(dashboard)/bills/billExcelExport.ts': `export const buildBillExportWorkbook=()=>{},buildCashFlowExportWorkbook=()=>{},buildVoucherExportWorkbook=()=>{},downloadExcelWorkbook=()=>{};`,
};
const fixture=`import React from 'react';import{createRoot}from'react-dom/client';import Page from './src/app/(dashboard)/bills/page.tsx';
createRoot(document.getElementById('root')).render(<Page/>);
setTimeout(()=>{const checks=[];const check=(n,v)=>checks.push([n,!!v]);try{
check('page fits viewport',document.documentElement.scrollWidth<=innerWidth);
const heading=[...document.querySelectorAll('h3')].find(e=>e.textContent.includes('Danh sách hóa đơn ('));
check('bill list rendered',!!heading);const header=heading.parentElement;const buttons=[...header.querySelectorAll('button')];
check('bill count includes the second API page',heading.textContent.includes('(2001)'));
check('bill total includes the second API page',document.body.textContent.includes('50.025.000 VND'));
check('net cash flow includes the second voucher page',document.body.textContent.includes('52.026.000 VND'));
const rects=buttons.map(e=>e.getBoundingClientRect());
check('all list controls fit header',rects.every(r=>r.left>=header.getBoundingClientRect().left&&r.right<=header.getBoundingClientRect().right+1));
check('list controls do not overlap',rects.every((a,i)=>rects.every((b,j)=>i===j||a.right<=b.left+1||b.right<=a.left+1||a.bottom<=b.top+1||b.bottom<=a.top+1)));
if(innerWidth<640){check('touch controls at least 44px',rects.every(r=>r.height>=44));const list=document.querySelector('article')?.parentElement;check('mobile list uses page scrolling',list&&getComputedStyle(list).overflowY==='visible');}
const date=[...document.querySelectorAll('span')].find(e=>e.textContent==='Khoảng thời gian')?.parentElement.querySelector('button');check('date control fits viewport',date&&date.getBoundingClientRect().right<=innerWidth);
const dateValue=date.querySelector('span');check('both dates visible',dateValue.scrollWidth<=dateValue.clientWidth+1&&getComputedStyle(dateValue).textOverflow!=='ellipsis');
const edits=[...document.querySelectorAll('button[aria-label^="Sửa hóa đơn"]')].filter(e=>e.getBoundingClientRect().width>0);check('edit actions available',edits.length===10);
}catch(e){check(e.message,false)}const pre=document.createElement('pre');pre.id='result';pre.textContent=JSON.stringify(checks);document.body.append(pre);},500);`;
const bundle=await build({stdin:{contents:fixture,resolveDir:process.cwd(),loader:'jsx'},bundle:true,write:false,format:'iife',jsx:'automatic',alias:{'@':resolve('src')},define:{'process.env.NODE_ENV':'"production"','import.meta.env':'{}'},plugins:[{name:'fixtures',setup(b){b.onLoad({filter:/\.[jt]sx?$/},args=>{const path=args.path.replaceAll('\\','/');const match=Object.keys(mocks).find(key=>path.endsWith('/src/'+key));if(match)return{contents:mocks[match],loader:'tsx'};});}}]});
let failed=false;
for(const width of [320,390,768,1440]){
  const content=`<!doctype html><meta charset="utf-8"><style>${readFileSync(join(dir,'style.css'),'utf8')}</style><div id="root"></div><script>${bundle.outputFiles[0].text.replaceAll('</script','<\\/script')}</script>`;
  const html=join(dir,`page-${width}.html`);
  writeFileSync(html,`<!doctype html><iframe style="border:0;width:${width}px;height:2400px" srcdoc="${content.replaceAll('&','&amp;').replaceAll('"','&quot;').replaceAll('<','&lt;')}"></iframe><script>const t=setInterval(()=>{const p=document.querySelector('iframe').contentDocument.querySelector('#result');if(p){clearInterval(t);document.body.append(p.cloneNode(true))}},50)</script>`);
  const run=spawnSync('C:/Program Files/Google/Chrome/Application/chrome.exe',['--headless','--disable-gpu','--no-sandbox',`--user-data-dir=${join(dir,'profile-'+width)}`,`--window-size=${Math.max(width+20,500)},2500`,'--virtual-time-budget=5000','--dump-dom',`--screenshot=${join(dir,'page-'+width+'.png')}`,pathToFileURL(html).href],{encoding:'utf8',timeout:30000,maxBuffer:4*1024*1024});
  assert.equal(run.status,0,run.stderr);const found=run.stdout.match(/<pre id="result">([^<]+)<\/pre>/);assert.ok(found,'browser fixture must finish');const checks=JSON.parse(found[1].replaceAll('&amp;','&'));console.log(width,checks);failed ||= checks.some(([,value])=>!value);
}
console.log('Screenshots: '+dir);assert.ok(!failed,'responsive bill checks failed');
