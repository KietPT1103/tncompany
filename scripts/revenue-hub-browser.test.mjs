import { build } from 'esbuild';
import { writeFileSync, readFileSync, readdirSync, mkdirSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import assert from 'node:assert/strict';
const directory = process.env.REVENUE_TEST_OUTPUT || resolve('artifacts/revenue-hub');
mkdirSync(directory,{recursive:true});
const code = `
import React from 'react';
import {createRoot} from 'react-dom/client';
import {MemoryRouter,Routes,Route,useLocation} from 'react-router-dom';
import RevenuePage from './src/features/revenue/RevenuePage.tsx';
import RevenueAccessCode from './src/features/outside-expenses/RevenueAccessCode.tsx';
import {DateRangePicker} from './src/components/ui/DateRangePicker.tsx';
// Keep quick ranges and the calendar in the same month as this fixture's assertions.
const RealDate=Date;
window.Date=class extends RealDate {
 constructor(...args){super(...(args.length?args:['2026-10-25T05:00:00Z']));}
 static now(){return new RealDate('2026-10-25T05:00:00Z').getTime();}
};
const metrics={revenue:1234567,cash:1000000,transfer:234567,cups:150,bakery:42,expense:50000,income:10000,bills:65};
const mo={room:4000000,retail:200000,surcharge:121000,collected:4321000,cash:1000000,transfer:3321000,expense:200000,other:0,bookings:8};
window.testAuth={user:null,loading:false};
localStorage.removeItem('tn_revenue_access_token');
let accessValid=true,accessHang=false,generated=0,scopedAccess=false;const revenueToken='a'.repeat(64);
let requests=[],fail=false,delay=30;
window.fetch=async(url,options)=>{
 if(String(url).includes('revenue-access-code.php')){
  if(!options.method||options.method==='GET')return new Response(JSON.stringify({ok:true,data:{scopes:[{source:'tnservice',store:'cafe',name:'Cafe',active:true},{source:'tnservice',store:'other',name:'Other',active:false}]}}));
  generated++;const body=JSON.parse(options.body);return new Response(JSON.stringify({ok:true,data:body.action==='revoke'?{revoked:true}:body.action==='link'&&body.scope?.store==='cafe'?{path:'/d/AbCdEf0123456789'}:{code:body.code||'ABCD-1234-5678-90EF'}}));
 }
 if(String(url).includes('revenue-access.php')){
  if(accessHang)await new Promise(r=>setTimeout(r,30000));
  if(options.method==='POST'){const ok=JSON.parse(options.body).code==='Open-123';return new Response(JSON.stringify({ok,data:{token:revenueToken},error:ok?undefined:'Mã xem doanh thu không đúng.'}),{status:ok?200:403});}
  return new Response(JSON.stringify({ok:true,data:{unlocked:accessValid&&new Headers(options.headers).get('Authorization')==='Bearer '+revenueToken,scope:scopedAccess?{source:'tnservice',store:'cafe'}:null}}));
 }
 if(!accessValid||new Headers(options.headers).get('Authorization')!=='Bearer '+revenueToken)return new Response(JSON.stringify({ok:false,error:'Vui lòng nhập mã xem doanh thu.',meta:{code:'REVENUE_LOCKED'}}),{status:403});
 const q=new URL(String(url),'http://test').searchParams;requests.push(q);const source=q.get('source');const from=q.get('from'),to=q.get('to');
 const data={version:1,source,from,to,updatedAt:'2026-10-25T10:30:00Z',totals:source==='tnservice'?metrics:mo,stores:[{id:'cafe',name:'Cà phê'}],days:[{date:from,totals:source==='tnservice'?metrics:mo,shifts:{shift_1:metrics,shift_2:{...metrics,revenue:0},shift_3:{...metrics,revenue:0}},transactions:[{type:'room',code:'MO-1',room:'Phòng Mơ',amount:4000000,time:'2026-10-25T03:00:00Z',payment:'transfer'}]}]};
 if(source==='tnservice') data.cashflow={complete:true,provisional:false,grossHandover:30000000,outsideExpense:15000000,netHandover:15000000,days:[{date:from,grossHandover:30000000,outsideExpense:15000000,netHandover:15000000,complete:true,provisional:false,syncStatus:'ready',lastSyncedAt:'2026-10-25T10:30:00Z',expenses:[{name:'Chi quảng cáo',amount:15000000,storeId:'cafe'}],shifts:[{id:'s1',storeId:'cafe',label:'Ca 1',baseHandover:10000000,transferIn:0,transferOut:10000000,handover:0,outsideExpense:0,netHandover:0,status:'closed'},{id:'s2',storeId:'cafe',label:'Ca 2',baseHandover:10000000,transferIn:0,transferOut:0,handover:10000000,outsideExpense:0,netHandover:10000000,status:'closed'},{id:'s3',storeId:'cafe',label:'Ca 3',baseHandover:20000000,transferIn:10000000,transferOut:0,handover:20000000,outsideExpense:15000000,netHandover:5000000,status:'closed'}]}]};
 data.stores.push(...Array.from({length:8},(_,index)=>({id:'cart-'+index,name:'Quầy take away '+(index+1)})));
 if(source==='tnservice'&&q.get('store')==='all'){
  data.cashflow.complete=false;data.cashflow.outsideExpense=null;data.cashflow.netHandover=null;
  Object.assign(data.cashflow.days[0],{complete:false,outsideExpense:null,netHandover:null,syncStatus:'missing'});
 }
 const bad=fail;await new Promise(r=>setTimeout(r,delay));return new Response(JSON.stringify({ok:!bad,data,error:bad?'Nguồn tạm ngưng':undefined}),{status:bad?502:200});
};
const root=createRoot(document.getElementById('root'));
function Login(){return <pre id='login-target'>{useLocation().search}</pre>}
const render=()=>root.render(<MemoryRouter initialEntries={['/doanh-thu?source=tnservice&from=2026-10-25&to=2026-10-25']}><Routes><Route path='/doanh-thu' element={<RevenuePage/>}/><Route path='/login' element={<Login/>}/></Routes></MemoryRouter>);
render();
const checks=[];const check=(n,v)=>checks.push([n,!!v,...(v?[]:[document.getElementById('root').textContent.slice(0,500),requests.at(-1)?.toString()])]);
const wait=(ms=120)=>new Promise(r=>setTimeout(r,ms));
const fill=(element,value)=>{Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value').set.call(element,value);element.dispatchEvent(new Event('input',{bubbles:true}));};
const btn=t=>[...document.querySelectorAll('button')].find(b=>b.textContent.trim()===t);
(async()=>{
 await wait(200);check('public visitor sees code gate',!!document.querySelector('input[type="password"]')&&!document.querySelector('#login-target'));check('no report fetched before unlock',requests.length===0);
 fill(document.querySelector('input[type="password"]'),'wrong');btn('Mở trang doanh thu').click();await wait(200);check('wrong code stays locked',!!document.querySelector('[role="alert"]')&&requests.length===0);
 fill(document.querySelector('input[type="password"]'),'Open-123');btn('Mở trang doanh thu').click();await wait(450);check('unlock remembers token not code',localStorage.getItem('tn_revenue_access_token')===revenueToken);
 check('TN report loads',document.getElementById('root').textContent.includes('1.234.567'));check('all three shifts visible',document.getElementById('root').textContent.includes('Ca 3'));
 const cf=document.querySelector('section[aria-label="Dòng tiền thực tế"]');const costs=cf?.querySelector('details[data-expense-list]');
 check('vertical cash subtraction shows correct total',cf?.textContent.includes('30.000.000')&&cf?.textContent.includes('15.000.000')&&cf?.textContent.includes('Bàn giao sau chi'));
 check('outside expense list starts collapsed',costs&&!costs.open&&!costs.querySelector('li').checkVisibility());
 check('formula is above outside expense list',Boolean(cf.querySelector('dl').compareDocumentPosition(costs)&Node.DOCUMENT_POSITION_FOLLOWING));
 costs.querySelector('summary').click();await wait();check('expanded expense shows name and amount',costs.open&&costs.textContent.includes('Chi quảng cáo')&&costs.textContent.includes('15.000.000'));costs.querySelector('summary').click();await wait();
 check('no mobile overflow',document.documentElement.scrollWidth<=innerWidth);
 check('master defaults to all counters',requests[0].get('store')==='all'&&btn('Tất cả quầy').getAttribute('aria-pressed')==='true');
 check('counter dropdown is removed',!document.querySelector('select[aria-label="Quầy"]'));
 const counterBar=document.querySelector('[aria-label="Quầy và hệ thống"]');
 check('all counters fit without horizontal scrolling',counterBar.scrollWidth<=counterBar.clientWidth);
 check('counter buttons wrap into visible rows',counterBar.querySelectorAll('button').length===12&&getComputedStyle(counterBar).display==='grid');
 btn('Tất cả quầy').click();await wait(250);
 const combined=document.querySelector('section[aria-label="Dòng tiền thực tế"]');
 check('all counters retain expense total with missing sources',combined.textContent.includes('15.000.000')&&combined.textContent.includes('Tạm tính'));
 const list=combined.querySelector('details[data-expense-list]');list.querySelector('summary').click();await wait();
 check('all counters show visible counter tag',list.querySelector('[data-store-tag="cafe"]')?.checkVisibility());
 check('all counters no mobile overflow',document.documentElement.scrollWidth<=innerWidth);
 btn('Cà phê').click();await wait(250);
 check('single counter hides counter tags',!document.querySelector('[data-store-tag]'));
 check('one day hides chart' ,!document.querySelector('[aria-label="Doanh thu theo ngày"]'));
 const n=requests.length;document.querySelector('button[aria-label="Tải lại"]').click();await wait(250);check('reload fetches again',requests.length===n+1);
 btn('7 ngày').click();await wait(250);check('quick range applies',requests.at(-1).get('from')!==requests.at(-1).get('to'));check('multiple days show chart',!!document.querySelector('[aria-label="Doanh thu theo ngày"]'));
 const picker=document.querySelector('button[aria-haspopup="dialog"]');check('one date range field',!!picker&&!document.querySelector('input[type="date"]'));picker.click();await wait();
 check('calendar opens without mobile overflow',!!document.querySelector('[role="dialog"]')&&document.documentElement.scrollWidth<=innerWidth);
 const day=value=>[...document.querySelectorAll('[role="dialog"] button')].find(b=>b.textContent.trim()===String(value));
 const beforePick=requests.length;day(25).click();await wait();check('first date waits for second click',requests.length===beforePick);day(26).click();await wait(250);
 check('two date clicks apply automatically',!document.querySelector('[role="dialog"]')&&requests.at(-1).get('from')==='2026-10-25'&&requests.at(-1).get('to')==='2026-10-26');
 document.querySelector('button[aria-haspopup="dialog"]').click();await wait();day(25).click();await wait();day(25).click();await wait(250);check('same date twice hides chart',requests.at(-1).get('from')===requests.at(-1).get('to')&&!document.querySelector('[aria-label="Doanh thu theo ngày"]'));

 delay=500;btn('Mơ 1').click();await wait(30);check('old source cleared while loading',!document.getElementById('root').textContent.includes('1.234.567'));btn('Cà phê').click();delay=20;await wait(650);check('stale Mo response ignored',!document.getElementById('root').textContent.includes('4.321.000')&&document.getElementById('root').textContent.includes('1.234.567'));
 fail=true;btn('Mơ 1').click();await wait(250);check('source error visible',document.querySelector('[role="alert"]')?.textContent.includes('Nguồn tạm ngưng'));fail=false;btn('Thử lại').click();await wait(250);check('retry restores Mo report',document.getElementById('root').textContent.includes('4.321.000'));check('Mo has distinct native fields',document.getElementById('root').textContent.includes('Tiền phòng')&&!document.getElementById('root').textContent.includes('Ly nước'));
 check('Mo 1 resets previous store',requests.at(-1).get('store')==='all');
 btn('Mơ 2').click();await wait(250);
 check('second branch selected',requests.at(-1).get('source')==='mohomestay'&&requests.at(-1).get('store')==='branch-2'&&btn('Mơ 2').getAttribute('aria-pressed')==='true');
 check('mobile Mo no overflow',document.documentElement.scrollWidth<=innerWidth);
 delay=30000;document.querySelector('button[aria-label="Tải lại"]').click();await wait(14300);check('slow source times out with retry',document.querySelector('[role="alert"]')?.textContent.includes('Tải dữ liệu quá lâu'));delay=20;btn('Cà phê').click();await wait(250);check('other source remains usable after timeout',document.getElementById('root').textContent.includes('1.234.567'));
 accessValid=false;document.querySelector('button[aria-label="Tải lại"]').click();await wait(200);
 check('revoked token returns to code gate',!!document.querySelector('input[type="password"]')&&!document.querySelector('section[aria-label="Dòng tiền thực tế"]'));
 check('revoked token removed',!localStorage.getItem('tn_revenue_access_token'));accessValid=true;
 root.unmount();
 const adminRoot=createRoot(document.getElementById('root'));let adminChanges=0;
 adminRoot.render(<DateRangePicker label="Khoảng ngày admin" startDate="2026-10-25" endDate="2026-10-25" onChange={()=>adminChanges++}/>);await wait();document.querySelector('button[aria-haspopup="dialog"]').click();await wait();day(25).click();await wait();day(26).click();await wait();check('admin picker still waits for apply',adminChanges===0&&!!document.querySelector('[role="dialog"]'));btn('Áp dụng').click();await wait();check('admin apply still works',adminChanges===1&&!document.querySelector('[role="dialog"]'));adminRoot.unmount();
 const root2=createRoot(document.getElementById('root'));accessHang=true;localStorage.setItem('tn_revenue_access_token',revenueToken);
 root2.render(<MemoryRouter initialEntries={['/doanh-thu?source=tnservice&from=2026-10-25&to=2026-10-25']}><RevenuePage/></MemoryRouter>);await wait(14200);
 check('stalled access check offers retry',!!document.querySelector('[role="alert"]')&&!!btn('Thử lại'));accessHang=false;btn('Thử lại').click();await wait(350);
 check('remembered token opens without login or code prompt',!!document.querySelector('section[aria-label="Dòng tiền thực tế"]')&&!document.querySelector('input[type="password"]'));root2.unmount();
 localStorage.removeItem('tn_revenue_access_token');const root3=createRoot(document.getElementById('root'));root3.render(<MemoryRouter><RevenuePage/></MemoryRouter>);await wait(150);check('clearing browser storage requires code again',!!document.querySelector('input[type="password"]'));root3.unmount();
 scopedAccess=true;localStorage.setItem('tn_revenue_access_token',revenueToken);
 const scopedRoot=createRoot(document.getElementById('root'));scopedRoot.render(<MemoryRouter initialEntries={['/doanh-thu?source=mohomestay&store=other']}><RevenuePage/></MemoryRouter>);await wait(300);
 check('counter code overrides forged URL filters',requests.at(-1).get('source')==='tnservice'&&requests.at(-1).get('store')==='cafe');
 check('counter code hides all other source buttons',!btn('Mơ 1')&&![...document.querySelectorAll('button')].some(b=>b.textContent.trim().startsWith('Tất cả')));
 check('counter name is visible',document.getElementById('root').textContent.includes('Cà phê'));
 btn('7 ngày').click();await wait(200);check('counter remains locked when changing date',requests.at(-1).get('store')==='cafe');
 btn('Đổi mã xem doanh thu').click();await wait(100);check('visitor can change shared code',!!document.querySelector('input[type="password"]')&&!localStorage.getItem('tn_revenue_access_token'));
 scopedRoot.unmount();scopedAccess=false;
 const root4=createRoot(document.getElementById('root'));root4.render(<RevenueAccessCode/>);await wait(150);
 btn('Tạo mã xem doanh thu ngẫu nhiên').click();await wait(150);check('admin generates a code',generated===1&&document.querySelector('code')?.textContent==='ABCD-1234-5678-90EF');
 fill(document.querySelector('input'),'My-Own-123');btn('Lưu mã tự nhập').click();await wait(150);check('admin saves own code',generated===2&&document.querySelector('code')?.textContent==='My-Own-123');
 check('code controls fit mobile width',document.documentElement.scrollWidth<=innerWidth);
 btn('Quản lý link từng quầy').click();await wait(150);check('admin selects a counter',document.querySelector('select')?.value==='tnservice:cafe');
 btn('Tạo link cho quầy').click();await wait(150);check('admin generates scoped link without code field',generated===3&&document.querySelector('[data-revenue-counter-link]')?.getAttribute('href')===location.origin+'/d/AbCdEf0123456789'&&!document.querySelector('section[aria-label="Link riêng từng quầy"] input'));
 btn('Thu hồi link quầy').click();await wait(150);check('admin revokes selected counter',generated===4&&btn('Thu hồi link quầy').disabled&&!document.querySelector('[data-revenue-counter-link]'));
 const pre=document.createElement('pre');pre.id='test-result';pre.textContent=JSON.stringify(checks);document.body.append(pre);
})().catch(e=>{const p=document.createElement('pre');p.id='test-result';p.textContent=JSON.stringify([['exception '+e.stack,false]]);document.body.append(p)});
`;
const bundled=await build({stdin:{contents:code,resolveDir:process.cwd(),loader:'tsx'},bundle:true,write:false,format:'iife',platform:'browser',jsx:'automatic',alias:{'@':resolve('src')},plugins:[{name:'test-auth',setup(build){build.onResolve({filter:/context\/AuthContext/},()=>({path:'auth',namespace:'test-auth'}));build.onLoad({filter:/.*/,namespace:'test-auth'},()=>({contents:'export const useAuth = () => window.testAuth;',loader:'js'}));}}],define:{'import.meta.env':'{}','process.env.NODE_ENV':'"production"'},logLevel:'silent'});
const asset=readdirSync('dist/assets').find(n=>n.startsWith('index-')&&n.endsWith('.css'));
const css=readFileSync(join('dist/assets',asset),'utf8');
const fixtures = new Map();
const server = createServer((request, response) => {
 const html = fixtures.get(request.url);
 response.writeHead(html ? 200 : 404, {'Content-Type':'text/html; charset=utf-8'});
 response.end(html || 'Not found');
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = 'http://127.0.0.1:' + server.address().port;
try {
for(const [width,height] of [[360,900],[1440,1100]]){
 const fixture='<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>#test-result{display:none}'+css+'</style><div id="root"></div><script>'+bundled.outputFiles[0].text.replaceAll('</script','<\\/script')+'</script>';
 fixtures.set('/fixture-'+width,fixture);
 const html=join(directory,'test-'+width+'.html');
 const wrapper='<!doctype html><style>body{margin:0}iframe{border:0}#test-result{display:none}</style><iframe id="frame" style="width:'+width+'px;height:'+height+'px" src="/fixture-'+width+'"></iframe><script>const timer=setInterval(()=>{const p=document.getElementById("frame").contentDocument.querySelector("#test-result");if(p){clearInterval(timer);const pre=document.createElement("pre");pre.id="test-result";pre.textContent=p.textContent;document.body.append(pre)}},100)</script>';
 writeFileSync(html,wrapper);fixtures.set('/test-'+width,wrapper);
 const run=await new Promise((resolve,reject)=>{
  const child=spawn('C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',['--headless','--disable-gpu','--no-sandbox','--disable-extensions','--disable-background-networking','--no-first-run','--user-data-dir='+join(directory,'profile-'+width),'--window-size=1500,1250','--virtual-time-budget=40000','--dump-dom','--screenshot='+join(directory,'revenue-'+width+'.png'),origin+'/test-'+width],{windowsHide:true});
  let stdout='',stderr='';const timer=setTimeout(()=>{child.kill();reject(new Error('Browser timed out'));},30000);
  child.stdout.on('data',chunk=>stdout+=chunk);child.stderr.on('data',chunk=>stderr+=chunk);
  child.on('error',error=>{clearTimeout(timer);reject(error)});child.on('close',status=>{clearTimeout(timer);resolve({status,stdout,stderr})});
 });
 assert.equal(run.status,0,run.stderr);const match=run.stdout.match(/<pre id="test-result">([^<]+)<\/pre>/);assert.ok(match,'Browser did not complete checks');const checks=JSON.parse(match[1].replaceAll('&amp;','&'));console.log(width,checks);assert.ok(checks.every(([,ok])=>ok),'Revenue UI failed');
}
} finally { await new Promise(resolve=>server.close(resolve)); }
console.log('Screenshots: '+directory);
