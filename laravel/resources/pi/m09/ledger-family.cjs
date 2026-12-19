'use strict';
// Only verified local registry originals; title + ordinal + printed date, never filenames as fiscal year.
const {createHash}=require('node:crypto');
const H=x=>createHash('sha256').update(x).digest('hex');
const id=x=>/^PERWALI[1-9]\d*_\d{4}$/.test(x);
const ORD={PERTAMA:1,KEDUA:2,KETIGA:3,KEEMPAT:4,KELIMA:5,KEENAM:6,KETUJUH:7,KEDELAPAN:8,KESEMBILAN:9,KESEPULUH:10};
function title(page,expectedId){
 const t=page.replace(/\s+/g,' ').toUpperCase();
 const head=/PERATURAN WALI KOTA YOGYAKARTA NOMOR\s+(\d+)\s+TAHUN\s+(\d{4})\s+TENTANG\s+(.+?)\s+DENGAN RAHMAT TUHAN YANG MAHA ESA/.exec(t);
 if(!head)return {state:'TITLE_UNOBSERVED'};
 const [,num,yr,subject]=head,actual='PERWALI'+Number(num)+'_'+yr;
 if(actual!==expectedId)return {state:'TITLE_ID_CONFLICT'};
 const base=/^PENJABARAN ANGGARAN PENDAPATAN DAN BELANJA DAERAH TAHUN ANGGARAN (\d{4})$/.exec(subject);
 if(base)return {state:'FISCAL_TITLE',year:Number(base[1]),base:actual,ordinal:0,title_sha256:H(subject)};
 const am=/^PERUBAHAN(?: ([A-Z]+))? ATAS PERATURAN WALI KOTA YOGYAKARTA NOMOR (\d+) TAHUN (\d{4}) TENTANG PENJABARAN ANGGARAN PENDAPATAN DAN BELANJA DAERAH TAHUN ANGGARAN (\d{4})$/.exec(subject);
 if(am){const ordinal=am[1]?ORD[am[1]]:1;if(!ordinal)return {state:'FISCAL_TITLE_UNSUPPORTED'}; return {state:'FISCAL_TITLE',year:Number(am[4]),base:'PERWALI'+Number(am[2])+'_'+am[3],ordinal,title_sha256:H(subject)};}
 if(/PENJABARAN ANGGARAN PENDAPATAN DAN BELANJA DAERAH/.test(subject))return {state:'FISCAL_TITLE_UNSUPPORTED'};
 return {state:'OTHER_TITLE'};
}
function selectFamily(catalog,observed,year){
 const hold=(reason,extra={})=>({state:'HOLD',reason,expected_ids:[],...extra});
 if(!Number.isInteger(year)||!Array.isArray(catalog)||!Array.isArray(observed)||catalog.length>80||new Set(catalog).size!==catalog.length||catalog.some(x=>!id(x)))return hold('LEDGER_CATALOG_HOLD');
 if(observed.some(x=>!catalog.includes(x.id)||(x.state==='FISCAL_TITLE'&&(!/^[A-F0-9]{64}$/i.test(x.sha256??'')||!/^[A-F0-9]{64}$/i.test(x.title_sha256??'')||!Number.isInteger(x.year))))||new Set(observed.map(x=>x.id)).size!==observed.length)return hold('LEDGER_IDENTITY_HOLD');
 // All Perwali in the year / preceding year must be examined, including entries whose verified bytes are missing.
 const relevant=catalog.filter(x=>[year-1,year].includes(Number(x.split('_')[1])));
 const unseen=relevant.filter(x=>!observed.some(o=>o.id===x&&['FISCAL_TITLE','OTHER_TITLE'].includes(o.state)));
 if(unseen.length)return hold('LEDGER_TITLE_OR_BYTES_UNAVAILABLE',{unseen});
 const fiscal=observed.filter(x=>x.state==='FISCAL_TITLE'&&x.year===year);
 const bases=fiscal.filter(x=>x.ordinal===0);
 if(bases.length!==1)return hold('BASE_MISSING_OR_AMBIGUOUS');
 const base=bases[0];if(fiscal.some(x=>x.base!==base.id))return hold('FISCAL_FAMILY_CONFLICT');
 const family=fiscal.sort((a,b)=>a.ordinal-b.ordinal);
 if(family.length>11||family.some((x,j)=>x.ordinal!==j)||new Set(family.map(x=>x.sha256)).size!==family.length)return hold('VERSION_ORDINAL_GAP_OR_DUPLICATE');
 return {state:'TRACKED_LEDGER_FAMILY_OBSERVED',expected_ids:family.map(x=>x.id),members:family.map(({id,ordinal,sha256,title_sha256})=>({id,ordinal,sha256,title_sha256})),history_complete:false};
}
module.exports={title,selectFamily};
