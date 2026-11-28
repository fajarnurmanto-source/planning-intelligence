#!/usr/bin/env node
// Prepare reviewed source scope from a clean, committed integrated product tree.
// Owner files are read-only. Default is a preview; --write saves only the repo manifest.
const fs=require('fs'),path=require('path'),cp=require('child_process'),crypto=require('crypto');
const repo=path.resolve(__dirname,'..');
const owner='D:/Research/PlanningIntelligence/planning-intelligence-v0.0-starter/planning-intelligence-v0.0/laravel';
const refs=['4c7adadc7b15421a3afea570302c348f3aeb54c8','450cf0b2a7dad92d7f96799c41b26efa438b0387','49d07c955add998d40693f5d4139a3fe0268def1'];
const args=process.argv.slice(2),write=args.includes('--write'),pin=args.find(a=>a.startsWith('--candidate-sha='))?.slice(16);
const git=(...a)=>cp.execFileSync('git',a,{cwd:repo,stdio:['ignore','pipe','ignore']});
const hash=b=>crypto.createHash('sha256').update(b).digest('hex').toUpperCase();
const utf8=b=>new TextDecoder('utf-8',{fatal:true}).decode(b);
const normalized=b=>Buffer.from(utf8(b).replace(/^\uFEFF/,'').replace(/\r\n/g,'\n').replace(/[\r\n]+$/,''));
try{
 if(args.some(a=>a!=='--write'&&!/^--candidate-sha=[a-f0-9]{40}$/.test(a))||!pin||git('rev-parse','HEAD').toString().trim()!==pin)throw Error('PI_APR_INTEGRATED_CENSUS_PIN_REQUIRED');
 if(git('diff','--name-only','HEAD','--','laravel').toString().trim())throw Error('PI_APR_INTEGRATED_CENSUS_PRODUCT_TREE_DIRTY');
 if(!fs.statSync(owner).isDirectory()||fs.lstatSync(owner).isSymbolicLink())throw Error('PI_APR_INTEGRATED_CENSUS_ORIGINAL_ROOT_HOLD');
 const names=git('diff','--name-only',refs[2],pin,'--','laravel').toString().trim().split(/\r?\n/).filter(n=>/^laravel\/(app|config|resources|routes|public)\//.test(n));
 const protectedPaths=['public/overview-r69c.json','public/favicon.ico','public/robots.txt','public/uu12-2011-r70a.pdf'];
 const rows=[],holds=[];
 for(const full of names){
  let blob;try{blob=git('show',pin+':'+full);}catch{holds.push({path:full,reason:'DELETION_NOT_ALLOWED'});continue;}
  const rel=full.slice(8),target=path.join(owner,rel),exists=fs.existsSync(target);
  if(exists&&(fs.lstatSync(target).isSymbolicLink()||!fs.statSync(target).isFile()))throw Error('PI_APR_INTEGRATED_CENSUS_TARGET_REPARSE_HOLD');
  const old=exists?fs.readFileSync(target):null;
  if(exists&&hash(normalized(old))===hash(normalized(blob)))continue;
  if(protectedPaths.includes(rel)||rel.startsWith('config/')){holds.push({path:rel,reason:'PROTECTED_SOURCE_DIFFERENCE'});continue;}
  let beforeRef=null,beforeBlob=null;
  for(const ref of refs){try{const b=git('show',ref+':'+full);if(exists&&hash(normalized(old))===hash(normalized(b))){beforeRef=ref;beforeBlob=b;break;}}catch{}}
  if(exists&&!beforeRef)holds.push({path:rel,reason:'UNKNOWN_INSTALLED_SOURCE_DRIFT'});
  const row={path:rel,operation:exists?'REPLACE':'ADD',source_blob_sha256:hash(blob),before_ref:beforeRef,before_sha256:old?hash(old):null,before_git_blob_sha256:beforeBlob?hash(beforeBlob):null};
  if(old){const text=utf8(old);row.before_utf8_bom=text.startsWith('\uFEFF');row.before_line_endings=(text.match(/\r\n/g)||[]).length===(text.match(/\n/g)||[]).length?'CRLF':(!text.includes('\r')?'LF':'MIXED');if(row.before_line_endings==='MIXED')row.before_crlf_lines=text.split('\n').map((v,i)=>v.endsWith('\r')?i+1:null).filter(v=>v!==null);}
  rows.push(row);
 }
 const manifest={schema:'PI_INTEGRATED_PROTECTED_RELEASE_V1',source_observation_commit:pin,candidate_laravel_tree:git('rev-parse',pin+':laravel').toString().trim(),file_count:rows.length,files:rows,explicit_login_source_scope:true,apply_authorization:'REQUIRES_EXPLICIT_OWNER_SCOPE_APPROVAL',protected_data:'DATABASE_ENV_APPKEY_ACCOUNTS_VAULT_LAUNCHER_UNCHANGED',excluded:['tests','development scripts','CI workflows','documentation','acceptance receipts','dependencies','database/migrations','environment/configuration','local-only assets'],production_admission:'DENIED'};
 if(holds.length){console.error(JSON.stringify({status:'HOLD',holds}));process.exitCode=2;return;}
 const body=JSON.stringify(manifest,null,2)+'\n';
 if(write)fs.writeFileSync(path.join(repo,'docs/acceptance/pi-integrated-release-manifest-20261128.json'),body);
 console.log(JSON.stringify({state:write?'MANIFEST_WRITTEN_SOURCE_ONLY':'READ_ONLY_PREVIEW',file_count:rows.length,replacements:rows.filter(r=>r.operation==='REPLACE').length,additions:rows.filter(r=>r.operation==='ADD').length,manifest_sha256:hash(Buffer.from(body)),candidate_laravel_tree:manifest.candidate_laravel_tree,files:rows.map(r=>r.path),owner_writes:0}));
}catch(e){console.error(/^PI_APR_[A-Z0-9_]+$/.test(e.message)?e.message:'PI_APR_INTEGRATED_CENSUS_HOLD');process.exitCode=2;}
