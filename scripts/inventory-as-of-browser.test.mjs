import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { mkdtempSync, writeFileSync, readFileSync, readdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { spawnSync } from 'node:child_process';

const dir=mkdtempSync(join(tmpdir(),'inventory-as-of-'));
const mocks=[
  [/checks[\\/]inventoryCheckExport\.ts$/,`export async function exportInventoryCheck(report,lines){window.exported={report,lines}}`],
  [/context[\\/]StoreContext\.tsx$/,`export const useStore=()=>({storeId:'cafe'});`],
  [/context[\\/]AuthContext\.tsx$/,`export const useAuth=()=>({user:{role:'admin',permissions:[]}});`],
  [/components[\\/]RoleGuard\.tsx$/,`export default function Guard({children}){return children}`],
  [/inventory[\\/]equipment-stock\.tsx$/,`export default function Equipment(){return null}`],
  [/inventory[\\/]StockAdjustmentButton\.tsx$/,`export function StockAdjustmentButton(){return <button>Adjust stock</button>}`],
  [/lib[\\/]inventoryPeriods\.ts$/,`export const inventoryToday=()=> '2026-12-03';export const inventoryPeriodRange=()=>({from:'2026-12-03',to:'2026-12-03'});`],
  [/services[\\/]ingredients\.ts$/,`export async function getIngredients(store,search,context,period){window.calls.push({store,...period});return {items:[{id:'milk',ingredientCode:'NL01',ingredientName:'Milk',stockQuantity:period?.stockDate==='2026-11-30'?10:8,purchaseToBaseFactor:1,purchaseUnit:'kg',unit:'kg',isActive:true,cost:1000,periodReceivedQuantity:0,periodIssuedQuantity:2}],suggestedCode:'NL02'}}`],
  [/services[\\/]inventoryCheckService\.ts$/,`const draft={id:'draft',checkCode:'KK-test',checkDate:'2026-11-30',note:'Stock count',status:'draft',createdAt:'2026-11-30 22:00:00',createdBy:'Admin',countedItemCount:1,decreaseQuantityTotal:2,increaseQuantityTotal:0,items:[{productCode:'NL01',productName:'Milk',systemQuantity:12,actualQuantity:10,note:'Counted',resolutionType:'adjustment'}]};export async function getAllInventoryChecks(){return [draft]}export async function saveInventoryCheck(payload){window.saved=payload;return {...draft,...payload}}export async function deleteInventoryCheck(){}`],
];
const fixture=`import React from 'react';import{createRoot}from'react-dom/client';import{MemoryRouter}from'react-router-dom';import Stock from './src/app/(dashboard)/inventory/stock.tsx';import Checks from './src/app/(dashboard)/product/checks/page.tsx';window.calls=[];window.confirm=()=>true;
const root=createRoot(document.getElementById('root'));const render=C=>root.render(<MemoryRouter><C/></MemoryRouter>);render(Stock);
const pause=()=>new Promise(r=>setTimeout(r,180));const find=t=>[...document.querySelectorAll('button')].find(b=>b.textContent.includes(t));
const setDate=(input,value)=>{Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(input,value);input.dispatchEvent(new Event('change',{bubbles:true}));input.dispatchEvent(new Event('input',{bubbles:true}));};
setTimeout(async()=>{const results=[];const check=(name,value)=>results.push([name,!!value]);try{
check('stock defaults to one date',document.querySelectorAll('input[type=date]').length===1);
check('stock request includes selected day',window.calls.at(-1).stockDate==='2026-12-03');
setDate(document.querySelector('input[type=date]'),'2026-11-30');await pause();
check('date picker requests historical day',window.calls.at(-1).stockDate==='2026-11-30');
check('historical row displays 10',document.querySelector('tbody tr td:nth-child(4)').textContent==='10');
check('historical direct adjustment hidden',!find('Adjust stock'));
check('date header describes closing stock',document.body.textContent.includes('Tồn cuối ngày'));
render(Checks);await pause();find('Xuất Excel').click();await pause();
check('saved export includes original date and all lines',window.exported?.report.date==='2026-11-30'&&window.exported.lines.length===1&&!window.exported.report.unsaved);
find('Mở nháp').click();await pause();find('Xuất Excel phiếu').click();await pause();
check('detail export labels live draft without saving it',window.exported?.report.unsaved===true&&window.exported.lines[0].actual===10&&!window.saved);
find('Đối chiếu tồn máy').click();await pause();
check('draft reconciliation requests original check day',window.calls.at(-1).stockDate==='2026-11-30');
check('reconciliation keeps actual counted number',document.querySelector('input[aria-label="Tồn thực Milk"]').value==='10');
find('Chốt kiểm kho').click();await pause();
check('delayed completion retains original check date',window.saved?.status==='completed'&&window.saved.checkDate==='2026-11-30');
}catch(e){check(e.message,false)}const pre=document.createElement('pre');pre.id='result';pre.textContent=JSON.stringify(results);document.body.append(pre);},400);`;
const bundle=await build({stdin:{contents:fixture,resolveDir:process.cwd(),loader:'jsx'},bundle:true,write:false,format:'iife',jsx:'automatic',alias:{'@':resolve('src')},define:{'process.env.NODE_ENV':'"production"','import.meta.env':'{}'},plugins:[{name:'mock-app-boundaries',setup(b){for(const [filter,contents] of mocks)b.onLoad({filter},()=>({contents,loader:'tsx'}));}}]});
const asset=readdirSync('dist/assets').find(name=>name.startsWith('index-')&&name.endsWith('.css'));
const css=readFileSync(join('dist/assets',asset),'utf8')+readFileSync('src/admin.css','utf8');
for(const width of [390,1280]){
  const html=join(dir,`test-${width}.html`);
  writeFileSync(html,`<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>${css}</style><div id="root"></div><script>${bundle.outputFiles[0].text.replaceAll('</script','<\\/script')}</script>`);
  const run=spawnSync('C:/Program Files/Google/Chrome/Application/chrome.exe',['--headless','--disable-gpu','--no-sandbox',`--user-data-dir=${join(dir,'profile-'+width)}`,`--window-size=${width},1000`,'--virtual-time-budget=7000','--dump-dom',`--screenshot=${join(dir,'page-'+width+'.png')}`,new URL('file:///'+html.replaceAll('\\','/')).href],{encoding:'utf8',timeout:30000,maxBuffer:6*1024*1024});
  assert.equal(run.status,0,run.stderr);const found=run.stdout.match(/<pre id="result">([^<]+)<\/pre>/);assert.ok(found,'browser fixture finished');
  const checks=JSON.parse(found[1].replaceAll('&amp;','&'));console.log(width,checks);assert.ok(checks.every(([,ok])=>ok),'dated stock browser checks');
}
console.log('Screenshots: '+dir);
