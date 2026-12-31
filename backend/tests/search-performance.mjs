// End-to-end 400k-product benchmark. Run only with the isolated search test database.
import { spawn } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { performance } from 'node:perf_hooks';
import assert from 'node:assert/strict';
if(process.env.DB_DATABASE!=='souqhub_search_test'||process.env.SCOUT_PREFIX!=='souqhub_benchmark_'||process.env.DB_CONNECTION!=='mysql')throw Error('Refusing: use the dedicated souqhub_search_test database and souqhub_benchmark_ index prefix.');
const root=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');
const meili=process.env.MEILISEARCH_HOST||'http://127.0.0.1:7700', key=process.env.MEILISEARCH_KEY, php=process.env.PHP_EXECUTABLE||'php';if(!key)throw Error('Set MEILISEARCH_KEY.');
const idx='souqhub_benchmark_variants', headers={'Content-Type':'application/json',Authorization:`Bearer ${key}`};
async function call(url,options={}){const r=await fetch(meili+url,{...options,headers});if(!r.ok)throw Error(`${url} ${r.status}: ${await r.text()}`);return r.json()}
async function waitTask(task){for(;;){const state=await call(`/tasks/${task.taskUid}`);if(state.status==='succeeded')return;if(['failed','canceled'].includes(state.status))throw Error(`Index task ${state.status}: ${JSON.stringify(state.error)}`);await new Promise(r=>setTimeout(r,500))}}
let count=0;
if(process.env.BENCH_REUSE==='1'){const stats=await call(`/indexes/${idx}/stats`);count=stats.numberOfDocuments;assert.equal(count,400000)}else{
const existing=await fetch(`${meili}/indexes/${idx}`,{headers});if(existing.status!==404)throw Error(`Refusing to overwrite existing index ${idx}.`);
await waitTask(await call('/indexes',{method:'POST',body:JSON.stringify({uid:idx,primaryKey:'id'})}));
await waitTask(await call(`/indexes/${idx}/settings`,{method:'PATCH',body:JSON.stringify({filterableAttributes:['category','maker','price_centimes'],sortableAttributes:['price_centimes'],searchableAttributes:['name','description','maker','sku']})}));
const sql="SELECT v.id,p.name,COALESCE(p.description,''),c.slug,s.shop_name,v.sku,v.price_centimes FROM variants v JOIN products p ON p.id=v.product_id JOIN categories c ON c.id=p.category_id JOIN seller_profiles s ON s.user_id=p.seller_id WHERE p.name LIKE 'Benchmark ceramic product %' ORDER BY v.id";
const dump=spawn('docker',['compose','exec','-T','mysql','mysql','-uroot','-plocal_root_only','--batch','--skip-column-names','souqhub_search_test','-e',sql],{cwd:path.resolve(root,'..'),stdio:['ignore','pipe','pipe']});
const dumpExit=new Promise(resolve=>dump.on('close',resolve));
let documents=[],pending=[];const flush=async()=>{if(!documents.length)return;pending.push(await call(`/indexes/${idx}/documents`,{method:'POST',body:JSON.stringify(documents)}));documents=[];if(pending.length>=4){await Promise.all(pending.map(waitTask));pending=[];process.stdout.write(`Indexed ${count} documents\n`)}};
let buffer='';
const addLine=async(line)=>{const [id,name,description,category,maker,sku,price]=line.replace(/\r$/,'').split('\t');if(!id)return;documents.push({id:Number(id),name,description,category,maker,sku,price_centimes:Number(price)});count++;if(documents.length===5000)await flush()};
for await(const chunk of dump.stdout){buffer+=chunk.toString('utf8');let newline;while((newline=buffer.indexOf('\n'))>=0){const line=buffer.slice(0,newline);buffer=buffer.slice(newline+1);await addLine(line)}}
if(buffer)await addLine(buffer);
const exitCode=await dumpExit;if(exitCode!==0)throw Error('Database export failed.');await flush();await Promise.all(pending.map(waitTask));assert.equal(count,400000);
}
const port=18190;const cacheArgs=process.env.BENCH_OPCACHE_DIR?['-d','opcache.enable=1','-d','opcache.enable_cli=1','-d',`opcache.file_cache=${process.env.BENCH_OPCACHE_DIR}`,'-d','opcache.file_cache_only=1']:['-d','opcache.enable=0'];const server=spawn(php,[...cacheArgs,'-S',`127.0.0.1:${port}`,'-t','public','public/index.php'],{cwd:root,env:{...process.env,SCOUT_DRIVER:'meilisearch',SCOUT_QUEUE:'false'},stdio:'ignore'});
try{
 let ready=false;for(let i=0;i<80;i++){if(await fetch(`http://127.0.0.1:${port}/up`).then(r=>r.ok).catch(()=>false)){ready=true;break}await new Promise(r=>setTimeout(r,250))}if(!ready)throw Error('Benchmark API server did not start.');
 const times=[];for(let i=0;i<120;i++){const started=performance.now();const r=await fetch(`http://127.0.0.1:${port}/api/v1/products?q=ceramic&category=home-living&page=${1+i%10}`);const data=await r.json();if(!r.ok||!data.data?.length||!data.facets?.category)throw Error(`Unexpected search response ${r.status}`);if(i>=20)times.push(performance.now()-started)}
 times.sort((a,b)=>a-b);const p95=times[Math.ceil(times.length*.95)-1];console.log(JSON.stringify({products:count,measured_requests:times.length,p95_ms:Math.round(p95*100)/100,target_ms:300,passes:p95<300,opcache:!!process.env.BENCH_OPCACHE_DIR,index:idx,database:'souqhub_search_test'}));
}finally{server.kill()}
