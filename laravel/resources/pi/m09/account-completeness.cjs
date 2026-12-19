'use strict';
const {createHash}=require('node:crypto');
const digest=s=>createHash('sha256').update(s).digest('hex');
function prove(detail){
 const hold=reason=>({state:'HOLD',reason});
 if(!detail||typeof detail.text!=='string')return hold('NO_SCOPE');
 const pages=detail.text.split('\f'), nodes=new Map();let total=null, url=null, expected=null, count=0, finished=false;
 for(const [i,p] of pages.entries()){
  if(finished)break;
  const foot=[...p.matchAll(/^\s*(https:\/\/sipd\.kemendagri\.go\.id\/\S+)\s+(\d+)\/(\d+)\s*$/gm)];
  if(foot.length!==1)return hold('PAGE_FOOTER_MISSING_OR_AMBIGUOUS');
  const f=foot[0];if(url===null){url=f[1];expected=Number(f[3]);}
  if(f[1]!==url||Number(f[2])!==i+1||Number(f[3])!==expected||expected<1)return hold('PAGE_SEQUENCE_CONFLICT');
  count++;
  for(const line of p.slice(0,f.index).split('\n')){
   const m=/^\s*(5(?:\.\d+){0,5})\s+(.+)$/.exec(line);
   const t=/Jumlah Anggaran Sub Kegiatan\s+Rp([\d.]+,\d{2})\s*$/.exec(line);
   if(t){if(total!==null)return hold('DUPLICATE_TOTAL');total=BigInt(t[1].replace(/[.,]/g,''));}
   if(!m)continue;
   const a=[...m[2].matchAll(/Rp(\d{1,3}(?:\.\d{3})*,\d{2})(?!\d)/g)];
   if(total!==null||nodes.has(m[1])||a.length!==1||!m[2].endsWith(a[0][0])&&!m[2].trimEnd().endsWith(a[0][0]))return hold('ACCOUNT_ROW_CONFLICT');
   nodes.set(m[1],{amount:BigInt(a[0][1].replace(/[.,]/g,'')),page:detail.first_page+i,hash:digest(line)});
  }
  finished=count===expected;
 }
 if(!finished||total===null||!nodes.has('5')||nodes.get('5').amount!==total)return hold('ROOT_OR_TOTAL_CONFLICT');
 const children=new Map();let leaves=0;
 for(const [k,v] of nodes){if(k!=='5'){const parent=k.slice(0,k.lastIndexOf('.'));if(!nodes.has(parent))return hold('MISSING_PARENT');children.set(parent,(children.get(parent)||0n)+v.amount);}}
 for(const [k,v] of nodes){if(children.has(k)){if(children.get(k)!==v.amount)return hold('SUBTOTAL_CONFLICT');}else{if(!/^5(?:\.\d+){4}\.\d{5}$/.test(k))return hold('INCOMPLETE_BRANCH');leaves++;}}
 if(!leaves)return hold('NO_LEAVES');
 return {state:'OBSERVED_HIERARCHY_COMPLETE_REVIEW_ONLY',total_cents:String(total),leaf_count:leaves,node_count:nodes.size,first_page:detail.first_page,last_page:detail.first_page+count-1,scope_sha256:digest(detail.text),nodes:[...nodes].map(([code,v])=>({code,amount_cents:String(v.amount),page:v.page,text_sha256:v.hash}))};
}
module.exports={prove};
