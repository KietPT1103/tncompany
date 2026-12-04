import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { mkdtempSync, writeFileSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { spawnSync } from 'node:child_process';
const dir=mkdtempSync(join(tmpdir(),'revenue-sheets-'));
writeFileSync(join(dir,'input.css'),'@tailwind base; @tailwind components; @tailwind utilities;');
const css=spawnSync(process.execPath,['node_modules/tailwindcss/lib/cli.js','-i',join(dir,'input.css'),'-o',join(dir,'style.css')],{encoding:'utf8'});assert.equal(css.status,0,css.stderr);
const mock=`const configs={};export async function revenueSheetRequest(store,month,body){window.requests??=[];window.requests.push({store,month,body});if(body?.action==='save')configs[store]={...body.config,month};return {config:configs[store]??null,enabled:true,serviceEmail:'revenue-sync-for-monthly-business-reports@example.iam.gserviceaccount.com',days:[{date:month+'-05',ready:true,values:[1173000,404000,20000,0,1000],status:body?.action==='sync'?'error':'pending',error:body?.action==='sync'?'Không tìm thấy ngày trong cột A.':null,syncedAt:null}]}}`;
const fixture=`import React from 'react';import{createRoot}from'react-dom/client';import Page from './src/features/revenue-sheets/RevenueSheetsPage.tsx';createRoot(document.getElementById('root')).render(<Page/>);
const pause=()=>new Promise(r=>setTimeout(r,100));const checks=[];const check=(n,v)=>checks.push([n,!!v]);
const fill=(e,v)=>{Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(e,v);e.dispatchEvent(new Event('input',{bubbles:true}));};const button=t=>[...document.querySelectorAll('button')].find(e=>e.textContent.includes(t));
(async()=>{await pause();try{
check('settings fit viewport',document.documentElement.scrollWidth<=innerWidth);check('sync disabled until configured',button('Đồng bộ tháng').disabled);
fill(document.querySelector('input[type=url]'),'https://docs.google.com/spreadsheets/d/test/edit');fill(document.querySelector('form input:not([type])'),'Tháng 12');await pause();document.querySelector('form').dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));await pause();
check('saves selected store and month',window.requests.at(-1).body?.action==='save'&&window.requests.at(-1).store==='cart');check('saved config enables manual sync',!button('Đồng bộ tháng').disabled);
fill(document.querySelector('form input:not([type])'),'Edited tab');await pause();check('dirty config blocks sync',button('Đồng bộ tháng').disabled);
fill(document.querySelector('form input:not([type])'),'Tháng 12');await pause();button('Đồng bộ tháng').click();await pause();check('per-day synchronization errors visible',document.body.textContent.includes('Không tìm thấy ngày trong cột A.')&&!!document.querySelector('[role=alert]'));
const store=document.querySelector('select');Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype,'value').set.call(store,'other');store.dispatchEvent(new Event('change',{bubbles:true}));await pause();await pause();check('switching store clears previous destination',document.querySelector('input[type=url]').value===''&&button('Đồng bộ tháng').disabled);
check('long email and results fit viewport',document.documentElement.scrollWidth<=innerWidth);
}catch(e){check(e.message,false)}const pre=document.createElement('pre');pre.id='result';pre.textContent=JSON.stringify(checks);document.body.append(pre);})();`;
const bundle=await build({stdin:{contents:fixture,resolveDir:process.cwd(),loader:'jsx'},bundle:true,write:false,format:'iife',jsx:'automatic',alias:{'@':resolve('src')},define:{'process.env.NODE_ENV':'"production"'},plugins:[{name:'fixtures',setup(b){b.onLoad({filter:/features[\\/]revenue-sheets[\\/]api\.ts$/},()=>({contents:mock,loader:'ts'}));b.onLoad({filter:/context[\\/]StoreContext\.tsx$/},()=>({contents:`import{useState}from'react';export function useStore(){const[storeId,setStoreId]=useState('cart');return{storeId,setStoreId,storesLoading:false,stores:[{id:'cart',name:'Quầy Cago'},{id:'other',name:'Quầy thứ hai'}]}}`,loader:'tsx'}));}}]});
for(const width of [320,390,1280]){
 const content=`<!doctype html><meta charset="utf-8"><style>${readFileSync(join(dir,'style.css'),'utf8')}</style><div id="root"></div><script>${bundle.outputFiles[0].text.replaceAll('</script','<\\/script')}</script>`;const html=join(dir,`page-${width}.html`);
 writeFileSync(html,`<!doctype html><iframe style="border:0;width:${width}px;height:1800px" srcdoc="${content.replaceAll('&','&amp;').replaceAll('"','&quot;').replaceAll('<','&lt;')}"></iframe><script>const t=setInterval(()=>{const p=document.querySelector('iframe').contentDocument.querySelector('#result');if(p){clearInterval(t);document.body.append(p.cloneNode(true))}},50)</script>`);
 const run=spawnSync('C:/Program Files/Google/Chrome/Application/chrome.exe',['--headless','--disable-gpu','--no-sandbox',`--user-data-dir=${join(dir,'profile-'+width)}`,`--window-size=${Math.max(width+20,500)},1900`,'--virtual-time-budget=6000','--dump-dom',`--screenshot=${join(dir,'page-'+width+'.png')}`,new URL('file:///'+html.replaceAll('\\','/')).href],{encoding:'utf8',timeout:30000,maxBuffer:4*1024*1024});
 assert.equal(run.status,0,run.stderr);const found=run.stdout.match(/<pre id="result">([^<]+)<\/pre>/);assert.ok(found,'browser fixture must finish');const checks=JSON.parse(found[1].replaceAll('&amp;','&'));console.log(width,checks);assert.ok(checks.every(([,value])=>value),'settings checks failed');
}
console.log('Screenshots: '+dir);
