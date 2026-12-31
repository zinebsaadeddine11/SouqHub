import { useEffect, useState } from 'react';
import { API, request, token } from './api';

type Message={id:number;author:string;body:string|null;attachment_name:string|null;created_at:string};
export async function downloadPrivate(path:string,filename:string){
 const response=await fetch(`${API}${path}`,{headers:{Authorization:`Bearer ${token()}`,Accept:'*/*'}});
 if(!response.ok){const detail=await response.json().catch(()=>({}));throw new Error(detail.message||'The file is not available yet.')}
 const blob=await response.blob();const url=URL.createObjectURL(blob);const a=document.createElement('a');a.href=url;a.download=filename;document.body.append(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);
}
export function DisputeThread({id,closed}:{id:number;closed:boolean}){
 const [open,setOpen]=useState(false);const [messages,setMessages]=useState<Message[]>([]);const [body,setBody]=useState('');const [file,setFile]=useState<File|null>(null);const [error,setError]=useState('');const [busy,setBusy]=useState(false);
 const load=async()=>{try{setMessages(await request<Message[]>(`/disputes/${id}/messages`))}catch(e){setError(e instanceof Error?e.message:'Could not load messages.')}};
 useEffect(()=>{if(open)void load()},[open,id]);
 const send=async(e:React.FormEvent<HTMLFormElement>)=>{e.preventDefault();if(!body.trim()&&!file){setError('Write a message or attach a file.');return}const form=e.currentTarget;const data=new FormData();if(body.trim())data.append('body',body.trim());if(file)data.append('attachment',file);try{setBusy(true);setError('');await request(`/disputes/${id}/messages`,{method:'POST',body:data});setBody('');setFile(null);form.reset();await load()}catch(e){setError(e instanceof Error?e.message:'Could not send message.')}finally{setBusy(false)}};
 return <div className="dispute-thread"><button className="link-action" onClick={()=>setOpen(!open)}>{open?'Hide conversation':'View conversation'} ↗</button>{open&&<div className="thread-panel"><div className="thread-title"><strong>Dispute #{id}</strong><button onClick={()=>void load()}>Refresh</button></div>{messages.length===0&&<p>No messages yet.</p>}{messages.map(m=><div className="thread-message" key={m.id}><strong>{m.author}</strong><small>{new Date(m.created_at).toLocaleString()}</small>{m.body&&<p>{m.body}</p>}{m.attachment_name&&<button className="link-action" onClick={()=>downloadPrivate(`/disputes/${id}/messages/${m.id}/attachment`,m.attachment_name!).catch(e=>setError(e.message))}>↓ {m.attachment_name}</button>}</div>)}{!closed&&<form onSubmit={send}><textarea value={body} onChange={e=>setBody(e.target.value)} maxLength={4000} placeholder="Write a message…"/><label>Attach PDF or image (up to 5 MB)<input type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" onChange={e=>setFile(e.target.files?.[0]||null)}/></label><button className="primary" disabled={busy}>Send message</button></form>}{error&&<p role="alert">{error}</p>}</div>}</div>;
}
