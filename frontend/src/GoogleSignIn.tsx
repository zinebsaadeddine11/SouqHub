import { useEffect, useRef, useState } from 'react';
import { post, request, type User } from './api';

declare global { interface Window { google?: { accounts: { id: { initialize: (options: {client_id:string; callback:(response:{credential:string})=>void})=>void; renderButton:(element:HTMLElement,options:Record<string,unknown>)=>void } } } } }
export function GoogleSignIn({onSuccess}:{onSuccess:(data:{token:string;user:User})=>void}) {
 const target=useRef<HTMLDivElement>(null); const [error,setError]=useState('');
 useEffect(()=>{let alive=true;
  request<{client_id:string|null}>('/auth/google/config').then(config=>{
   if(!alive)return; if(!config.client_id){setError('Google sign-in is not configured yet. Add GOOGLE_CLIENT_ID to the backend settings.');return}
   const render=()=>{if(!alive||!target.current||!window.google)return;window.google.accounts.id.initialize({client_id:config.client_id!,callback:async(response)=>{try{setError('');onSuccess(await post<{token:string;user:User}>('/auth/google',{credential:response.credential}))}catch(e){setError(e instanceof Error?e.message:'Google sign-in failed.')}}}); const width=Math.max(200,Math.min(320,target.current.clientWidth||320));target.current.replaceChildren();window.google.accounts.id.renderButton(target.current,{type:'standard',theme:'outline',size:'large',text:'continue_with',shape:'pill',width})};
   if(window.google){render();return}let script=document.querySelector<HTMLScriptElement>('script[data-google-identity]');if(!script){script=document.createElement('script');script.src='https://accounts.google.com/gsi/client';script.async=true;script.dataset.googleIdentity='true';document.head.appendChild(script)}script.addEventListener('load',render,{once:true});script.addEventListener('error',()=>{if(alive)setError('Could not load Google sign-in. Check your connection.')},{once:true});
  }).catch(e=>{if(alive)setError(e instanceof Error?e.message:'Unable to connect to the API.')});return()=>{alive=false};
 },[onSuccess]);
 return <><div className="google-button" ref={target}/>{error&&<p className="signin-note" role="status">{error}</p>}</>;
}
