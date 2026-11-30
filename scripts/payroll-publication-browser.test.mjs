import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { spawnSync } from 'node:child_process';
const dir=mkdtempSync(join(tmpdir(),'payroll-publication-'));
writeFileSync(join(dir,'input.css'),'@tailwind base; @tailwind utilities;');
const css=spawnSync(process.execPath,['node_modules/tailwindcss/lib/cli.js','-i',join(dir,'input.css'),'-o',join(dir,'style.css')],{encoding:'utf8'});
assert.equal(css.status,0,css.stderr);
const mock=`export async function lookupCatalog(){return {stores:[{id:'cafe',name:'Cà phê'}],periods:[{id:'p1',storeId:'cafe',name:'Đợt 2 tháng 11',startDate:'2026-11-16',endDate:'2026-11-30'}]}}
export async function lookupPayslip(v){if(v.code!=='001'||v.confirmCode!=='001')throw Error('Leading zero lost');return {period:{name:'Đợt 2 tháng 11',startDate:'2026-11-16',endDate:'2026-11-30'},entry:{code:'001',name:'Nguyễn Thị Hoàng Anh Phương Thảo',role:'Phục vụ',hours:100,hourlyRate:15000,multiplier:1,basePay:1500000,weekendHours:20,weekendRate:1000,weekendBonus:20000,attendanceBonus:50000,allowances:[{name:'Phụ cấp ca tối',amount:30000}],deductions:[{date:'2026-11-20',reason:'Điều chỉnh',amount:10000}],total:1590000,advance:500000,net:1090000,note:'Ghi chú đã được quản lý xác nhận.',shifts:[{date:'2026-11-21',inTime:'2026-11-21T08:00:00',outTime:'2026-11-21T16:00:00',hours:8,isValid:true,isWeekend:true}]}}}`;
const fixture=`import React from 'react';import{createRoot}from'react-dom/client';import Page from './src/features/payroll-publication/PayrollLookupPage.tsx';
createRoot(document.getElementById('root')).render(<Page/>);
const pause=()=>new Promise(r=>setTimeout(r,120));
setTimeout(async()=>{const checks=[];const check=(n,v)=>checks.push([n,!!v]);try{
check('form fits mobile width',document.documentElement.scrollWidth<=innerWidth);
const selects=document.querySelectorAll('select');const select=(e,v)=>{Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype,'value').set.call(e,v);e.dispatchEvent(new Event('change',{bubbles:true}));};
select(selects[0],'cafe');await pause();select(selects[1],'p1');await pause();
const fields=document.querySelectorAll('input');const fill=(e,v)=>{Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(e,v);e.dispatchEvent(new Event('input',{bubbles:true}));};
fill(fields[0],'001');fill(fields[1],'002');await pause();document.querySelector('form').dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));await pause();check('repeated code must match',!!document.querySelector('[role=alert]'));
fill(fields[1],'001');await pause();document.querySelector('form').dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));await pause();
check('code preserves leading zeroes and lookup succeeds',document.body.textContent.includes('Mã 001'));
check('renders daily shifts',document.body.textContent.includes('21/11/2026'));
check('renders attendance bonus once',document.body.textContent.split('Thưởng chuyên cần').length===2);
check('renders advances and net',document.body.textContent.includes('500.000')&&document.body.textContent.includes('1.090.000'));
check('payslip fits viewport',document.documentElement.scrollWidth<=innerWidth);
}catch(e){check(e.message,false)}const pre=document.createElement('pre');pre.id='result';pre.textContent=JSON.stringify(checks);document.body.append(pre);},300);`;
const bundle=await build({stdin:{contents:fixture,resolveDir:process.cwd(),loader:'jsx'},bundle:true,write:false,format:'iife',jsx:'automatic',alias:{'@':resolve('src')},define:{'process.env.NODE_ENV':'"production"'},plugins:[{name:'mock-api',setup(b){b.onLoad({filter:/features[\\/]payroll-publication[\\/]api\.ts$/},()=>({contents:mock,loader:'ts'}));}}]});
for(const width of [390,1024]){
const html=join(dir,`page-${width}.html`);const content=`<!doctype html><meta charset="utf-8"><style>${readFileSync(join(dir,'style.css'),'utf8')}</style><div id="root"></div><script>${bundle.outputFiles[0].text.replaceAll('</script','<\\/script')}</script>`;
writeFileSync(html,`<!doctype html><iframe style="border:0;width:${width}px;height:1800px" srcdoc="${content.replaceAll('&','&amp;').replaceAll('"','&quot;').replaceAll('<','&lt;')}"></iframe><script>const t=setInterval(()=>{const p=document.querySelector('iframe').contentDocument.querySelector('#result');if(p){clearInterval(t);document.body.append(p.cloneNode(true))}},50)</script>`);
const run=spawnSync('C:/Program Files/Google/Chrome/Application/chrome.exe',['--headless','--disable-gpu','--no-sandbox',`--user-data-dir=${join(dir,'profile-'+width)}`,`--window-size=${width},1900`,'--virtual-time-budget=7000','--dump-dom',`--screenshot=${join(dir,'page-'+width+'.png')}`,new URL('file:///'+html.replaceAll('\\','/')).href],{encoding:'utf8',timeout:30000,maxBuffer:8*1024*1024});
assert.equal(run.status,0,run.stderr);const found=run.stdout.match(/<pre id="result">([^<]+)<\/pre>/);assert.ok(found,'browser fixture must finish');const checks=JSON.parse(found[1].replaceAll('&amp;','&'));console.log(width,checks);assert.ok(checks.every(([,v])=>v),'browser checks failed');
}
console.log('Screenshots: '+dir);
