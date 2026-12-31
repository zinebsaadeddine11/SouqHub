type MarqueeProps = { items:string[]; kind:'announcement'|'ticker' };

export function Marquee({items,kind}:MarqueeProps) {
 const label=items.join(' · ');
 return <div className={kind} aria-label={label}><div className="marquee-track" aria-hidden="true">{[0,1].map(copy=><div className="marquee-group" key={copy}>{items.map((item,index)=><span key={`${copy}-${index}`}>{item}</span>)}</div>)}</div></div>;
}
