// Run only against the dedicated disposable souqhub_sales_test database.
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import { spawnSync } from 'node:child_process';

if (process.env.DB_DATABASE !== 'souqhub_sales_test' || process.env.DB_CONNECTION !== 'mysql' || !process.env.PAYMENT_WEBHOOK_SECRET || !process.env.CARRIER_WEBHOOK_SECRET) throw Error('Set DB_CONNECTION=mysql and DB_DATABASE=souqhub_sales_test. This script creates 1,000 orders.');
const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const php=process.env.PHP_EXECUTABLE || 'php';
const ports=Array.from({length:16},(_,i)=>18100+i);
const servers=ports.map(port=>spawn(php,['-d','opcache.enable=0','-S',`127.0.0.1:${port}`,'-t','public','public/index.php'],{cwd:root,env:{...process.env,SCOUT_DRIVER:'collection'},stdio:'ignore'}));
const api=(port,path)=>`http://127.0.0.1:${port}/api/v1${path}`;
try {
 for(let attempt=0;attempt<80;attempt++) {const checks=await Promise.all(ports.map(p=>fetch(`http://127.0.0.1:${p}/up`).then(r=>r.ok).catch(()=>false)));if(checks.every(Boolean))break;if(attempt===79)throw Error('Server startup failed');await new Promise(resolve=>setTimeout(resolve,250));}
 const login=await fetch(api(ports[0],'/auth/login'),{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({email:'buyer@souqhub.test',password:'password123'})});
 if(!login.ok)throw Error(`Login failed: ${login.status}`);
 const {token}=await login.json();
 const catalog=await fetch(api(ports[0],'/products')).then(r=>r.json());
 const variant=catalog.data.find(p=>p.sku==='BOWL-01');
 assert.equal(variant.stock_physical,100);assert.equal(variant.stock_reserved,0);
 const headers={'Content-Type':'application/json','Accept':'application/json',Authorization:`Bearer ${token}`};
 const results=await Promise.all(Array.from({length:1000},(_,i)=>fetch(api(ports[i%ports.length],'/checkout'),{method:'POST',headers,body:JSON.stringify({items:[{variant_id:variant.id,quantity:1}]})}).then(async r=>({status:r.status,data:r.status===201?await r.json():null})).catch(()=>({status:0,data:null}))));
 const counts=results.reduce((m,r)=>(m[r.status]=(m[r.status]||0)+1,m),{});
 assert.equal(counts[201],100);assert.equal(counts[422],900);
 const orderIds=results.filter(r=>r.status===201).map(r=>r.data.id);
 const signed=async(port,source,body,secret)=>{const payload=JSON.stringify(body);const response=await fetch(api(port,`/webhooks/${source}`),{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-SouqHub-Signature':createHmac('sha256',secret).update(payload).digest('hex')},body:payload});if(!response.ok)throw Error(`${source} failed: ${response.status} ${await response.text()}`)};
 await Promise.all(orderIds.map((id,i)=>signed(ports[i%ports.length],'payment',{event_id:`load-payment-${id}`,order_id:id,amount_centimes:31000},process.env.PAYMENT_WEBHOOK_SECRET)));
 const sellerLogin=await fetch(api(ports[0],'/auth/login'),{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({email:'sanaa@souqhub.test',password:'password123'})}).then(r=>r.json());
 const sellerHeaders={'Content-Type':'application/json','Accept':'application/json',Authorization:`Bearer ${sellerLogin.token}`};
 const sellerOrders=await fetch(api(ports[0],'/seller/orders'),{headers:sellerHeaders}).then(r=>r.json());
 const byOrder=new Map(sellerOrders.filter(s=>orderIds.includes(s.order_id)).map(s=>[s.order_id,s.id]));assert.equal(byOrder.size,100);
 const sellerStep=async(port,sub,status)=>{const response=await fetch(api(port,`/seller/orders/${sub}/advance`),{method:'POST',headers:sellerHeaders,body:JSON.stringify({status})});if(!response.ok)throw Error(`seller ${status}: ${response.status} ${await response.text()}`)};
 await Promise.all(orderIds.map(async(id,i)=>{const port=ports[i%ports.length],sub=byOrder.get(id);await sellerStep(port,sub,'accepted');await sellerStep(port,sub,'preparing');await signed(port,'carrier',{event_id:`load-ship-${sub}`,sub_order_id:sub,status:'shipped'},process.env.CARRIER_WEBHOOK_SECRET);await signed(port,'carrier',{event_id:`load-deliver-${sub}`,sub_order_id:sub,status:'delivered'},process.env.CARRIER_WEBHOOK_SECRET)}));
 const release=spawnSync(php,['artisan','souqhub:simulate-escrow-release'],{cwd:root,env:{...process.env,SCOUT_DRIVER:'collection'},encoding:'utf8'});if(release.status!==0)throw Error(`Release failed: ${release.stderr}`);
 const orders=await fetch(api(ports[0],'/orders'),{headers}).then(r=>r.json());
 const completed=orders.filter(o=>orderIds.includes(o.id)&&o.status==='completed').length;
 const after=await fetch(api(ports[0],'/products')).then(r=>r.json());const final=after.data.find(p=>p.id===variant.id);
 const admin=await fetch(api(ports[0],'/auth/login'),{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({email:'admin@souqhub.test',password:'password123'})}).then(r=>r.json());
 const ledger=await fetch(api(ports[0],'/admin/dashboard'),{headers:{Authorization:`Bearer ${admin.token}`}}).then(r=>r.json());
 console.log(JSON.stringify({counts,completed,stock_physical:final.stock_physical,stock_reserved:final.stock_reserved,ledger_debits:ledger.ledger_debits,ledger_credits:ledger.ledger_credits}));
 assert.equal(completed,100);assert.equal(final.stock_physical,0);assert.equal(final.stock_reserved,0);assert.equal(ledger.ledger_debits,ledger.ledger_credits);
} finally {for(const server of servers)server.kill();}
