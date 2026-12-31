import { useState } from 'react';
import { imageSource, request } from './api';

export function ProductImageUpload({productId,name,image,onSaved}:{productId:number;name:string;image:string|null;onSaved:()=>void}) {
 const [file,setFile]=useState<File|null>(null);const [error,setError]=useState('');const [message,setMessage]=useState('');const [busy,setBusy]=useState(false);
 const submit=async(e:React.FormEvent<HTMLFormElement>)=>{e.preventDefault();if(!file)return;const form=e.currentTarget;const data=new FormData();data.append('image',file);try{setBusy(true);setError('');setMessage('');await request(`/seller/products/${productId}/image`,{method:'POST',body:data});setFile(null);form.reset();setMessage('Photo enregistrée.');onSaved()}catch(e){setError(e instanceof Error?e.message:'Impossible de charger la photo.')}finally{setBusy(false)}};
 return <form className="product-image-form" onSubmit={submit}><img src={imageSource(image)} alt={`Photo de ${name}`}/><div><label>Photo du produit<input type="file" accept="image/jpeg,image/png,image/webp" required onChange={e=>setFile(e.target.files?.[0]||null)}/></label><small>JPG, PNG ou WebP · 5 Mo maximum</small><button className="link-action" disabled={busy||!file}>{busy?'Enregistrement…':'Enregistrer la photo ↗'}</button>{error&&<small role="alert">{error}</small>}{message&&<small role="status">{message}</small>}</div></form>;
}
