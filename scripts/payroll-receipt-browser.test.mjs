import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawnSync } from 'node:child_process';

const dir = mkdtempSync(join(tmpdir(), 'payroll-receipt-'));
const mock = `let checked=true;export async function publicationAction(id,action,values){
if(action==='receipts')return {items:[{entryId:'one',checked,editable:true,message:''},{entryId:'duplicate',checked:false,editable:false,message:'Duplicate code'}]};
if(values.entryId!=='one')throw Error('Wrong employee');
await new Promise(r=>setTimeout(r,50));
if(window.failWrite)throw Error('Sheet unavailable');checked=values.checked;return {item:{entryId:'one',checked,editable:true,message:''}};}`;
const fixture = `import React from 'react';import{createRoot}from'react-dom/client';import Checkbox,{usePayrollReceipts}from'./src/features/payroll-publication/PayrollReceiptCheckbox.tsx';
function App(){const receipts=usePayrollReceipts('payroll-1');return <><Checkbox receipts={receipts} entry={{id:'one',employeeName:'A'}}/><Checkbox receipts={receipts} entry={{id:'one',employeeName:'A detail'}}/><Checkbox receipts={receipts} entry={{id:'duplicate',employeeName:'Duplicate'}}/><p id="error">{receipts.error}</p><button id="reload" onClick={()=>receipts.refresh()}>Reload</button></>};createRoot(document.getElementById('root')).render(<App/>);
const pause=()=>new Promise(r=>setTimeout(r,160));
setTimeout(async()=>{const checks=[];const check=(n,v)=>checks.push([n,!!v]);try{
const boxes=()=>document.querySelectorAll('input');
check('reads existing Sheet x in both views',boxes()[0].checked&&boxes()[1].checked);
check('duplicate employee disabled',boxes()[2].disabled);
boxes()[0].click();await pause();check('uncheck updates both views',!boxes()[0].checked&&!boxes()[1].checked);
boxes()[1].click();await pause();check('detail check updates table',boxes()[0].checked&&boxes()[1].checked);
window.failWrite=true;boxes()[0].click();await pause();check('failed write reports error and disables retry until refreshed',document.getElementById('error').textContent.includes('Sheet unavailable')&&boxes()[0].disabled);
window.failWrite=false;document.getElementById('reload').click();await pause();check('refresh restores authoritative checked state',boxes()[0].checked&&!boxes()[0].disabled);
check('accessible checkbox name',boxes()[0].getAttribute('aria-label').includes('A'));
}catch(e){check(e.message,false)}const pre=document.createElement('pre');pre.id='result';pre.textContent=JSON.stringify(checks);document.body.append(pre);},350);`;
const bundle = await build({stdin:{contents:fixture,resolveDir:process.cwd(),loader:'jsx'},bundle:true,write:false,format:'iife',jsx:'automatic',define:{'process.env.NODE_ENV':'"production"'},plugins:[{name:'mock-api',setup(b){b.onLoad({filter:/features[\\/]payroll-publication[\\/]api\.ts$/},()=>({contents:mock,loader:'ts'}));}}]});
const html=join(dir,'test.html');
writeFileSync(html,`<!doctype html><meta charset="utf-8"><div id="root"></div><script>${bundle.outputFiles[0].text.replaceAll('</script','<\\/script')}</script>`);
const run=spawnSync('C:/Program Files/Google/Chrome/Application/chrome.exe',['--headless','--disable-gpu','--no-sandbox',`--user-data-dir=${join(dir,'profile')}`,'--virtual-time-budget=5000','--dump-dom',new URL('file:///'+html.replaceAll('\\','/')).href],{encoding:'utf8',timeout:30000,maxBuffer:4*1024*1024});
assert.equal(run.status,0,run.stderr);
const found=run.stdout.match(/<pre id="result">([^<]+)<\/pre>/);assert.ok(found,'browser test finished');
const checks=JSON.parse(found[1].replaceAll('&amp;','&'));console.log(checks);assert.ok(checks.every(([,v])=>v),'receipt browser checks');
