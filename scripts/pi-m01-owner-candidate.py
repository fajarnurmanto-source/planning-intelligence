"""Build a narrowly scoped owner overlay. No owner runtime access or installation."""
import hashlib, json, pathlib, subprocess, sys, shutil
current, baseline, out = map(pathlib.Path, sys.argv[1:4])
current=current.resolve(); baseline=baseline.resolve(); out=out.resolve()
BASE='4a7d1b4623bb3d6e6e0f3b08e9a153353aa90240'
OWNER_LOCK='3d5fba5cd2948e024a8992ff5432587fddc70c78b86cf501d90bfc1de7a2df6b'
OWNER_JSON='e4dc51cb1a988f06021f74fda0ff53f0897c43a5e13d43a9abcbf7e8d9a63d23'
OWNER_CONSOLE='6d92ba547d1316f9f2066c1148d13c5236ccf17c2252fabf58ec794e080a9374'
def git(root,*args): return subprocess.check_output(['git','-C',str(root),*args])
def sha(b): return hashlib.sha256(b).hexdigest()
def blob(root,path): return git(root,'show','HEAD:laravel/'+path)
assert git(baseline,'rev-parse','HEAD').decode().strip()==BASE
head=git(current,'rev-parse','HEAD').decode().strip()
old_json=json.loads(blob(baseline,'composer.json')); new_json=json.loads(blob(current,'composer.json'))
old_json['require']['laravel/framework']='^13.43'
for k,v in {'spatie/crawler':'9.4.3','symfony/dom-crawler':'8.1.10'}.items(): old_json['require'][k]=v
assert old_json==new_json, 'ROOT_CONSTRAINT_SCOPE_HOLD'
def packages(root):
    v=json.loads(blob(root,'composer.lock'))
    return {p['name']:p for p in v['packages']+v['packages-dev']}
old,new=packages(baseline),packages(current)
added=set(new)-set(old)
assert len(old)==119 and len(new)==122 and set(old)<=set(new)
assert added=={'spatie/crawler','spatie/robots-txt','symfony/dom-crawler'}, 'DEPENDENCY_SET_SCOPE_HOLD'
for k,p in old.items():
    if k=='laravel/framework':
        assert new[k]['version']=='v13.43.0' and new[k]['source']['reference']=='72aa7e151062e218704d8660f407e6070040d8bc'
    else:
        assert p['version']==new[k]['version'] and p.get('source',{}).get('reference')==new[k].get('source',{}).get('reference'), ('UNRELATED_PACKAGE_DRIFT',k)
def lf(b): return b.replace(b'\r\n',b'\n')
def crlf(b): return lf(b).replace(b'\n',b'\r\n')
assert sha(blob(baseline,'routes/console.php'))=='c4dfe3bf393946f822d265ec6b3192515142ea0d59673cd2c143a19d96be2a42', 'CANONICAL_CONSOLE_PIN_HOLD'
assert sha(crlf(blob(baseline,'routes/console.php')))==OWNER_CONSOLE, 'OWNER_CONSOLE_CRLF_PIN_HOLD'
print('PI_M01_OWNER_CONSOLE_EOL_RECONCILIATION=PASS')
assert blob(current,'routes/console.php').startswith(blob(baseline,'routes/console.php')), 'OWNER_CONSOLE_PREFIX_HOLD'
files=['composer.json','composer.lock','routes/console.php','config/pi_discovery.php',
       'app/Jobs/Pi/DiscoverOfficialPublications.php',
       'app/Services/Pi/Development/FullDocumentInventory.php',
       'app/Services/Pi/Development/DocumentEvidenceCatalogue.php',
       'app/Services/Pi/Development/DocumentEvidenceBenchmark.php',
       'app/Services/Pi/Development/OfficeDocumentEvidence.php',
       'resources/pi/publication-source-candidates.json','resources/pi/publication-obligation-registry.json']
discovery=['OfficialIndexParser','OfficialSourceRegistry','PublicationCandidateCatalogue','PublicationDiscoveryService','PublicationFrontier','PublicationIdentityHints','SecurePublicationHttp']
files += ['app/Services/Pi/Discovery/'+n+'.php' for n in discovery]
assert len(files)==18
out.mkdir(parents=True,exist_ok=False)
manifest=[]
old_paths=set(git(baseline,'ls-tree','-r','--name-only','HEAD','laravel').decode().splitlines())
for path in sorted(files):
    b=blob(current,path)
    if path=='composer.json': expected=OWNER_JSON
    elif path=='composer.lock': expected=OWNER_LOCK
    elif path=='routes/console.php': expected=OWNER_CONSOLE
    elif 'laravel/'+path in old_paths: expected=sha(blob(baseline,path))
    else: expected=None
    target=out/'overlay'/path;target.parent.mkdir(parents=True,exist_ok=True);target.write_bytes(b)
    fixture=baseline/'laravel'/path;fixture.parent.mkdir(parents=True,exist_ok=True);fixture.write_bytes(b)
    variants=[expected] if expected else []
    if expected and path not in ('composer.json','composer.lock'):
        original=blob(baseline,path)
        variants=sorted({expected,sha(original),sha(crlf(original))})
    manifest.append({'path':path,'baseline_sha256':expected,'baseline_allowed_exact_eol_sha256':variants,'target_sha256':sha(b),'bytes':len(b),'operation':'replace' if expected else 'create'})
# Only M01 tests and dependencies of the evidence-reader contract; not production payload.
for n in ['PublicationDiscoveryTest','PublicationFrontierRecoveryTest','DocumentEvidenceCatalogueTest','OfficeDocumentEvidenceTest','FullDocumentInventoryTest']:
    path='tests/Unit/'+n+'.php'
    dest=baseline/'laravel'/path
    dest.parent.mkdir(parents=True,exist_ok=True)
    dest.write_bytes(blob(current,path))
receipt={'schema':'PI_M01_OWNER_CANDIDATE_V1','source_commit':head,'owner_baseline_commit':BASE,'baseline_packages':119,'target_packages':122,'added_packages':{n:{'version':new[n]['version'],'reference':new[n]['source']['reference'],'dist_url':new[n]['dist']['url']} for n in sorted(added)},'files':manifest,'scope':'SOURCE_AND_LOCK_ONLY_HOSTED_FIXTURE_QUALIFICATION','owner_staging':'NOT_PERFORMED','runtime_deployment':'NOT_AUTHORIZED','scheduler_activation':'NOT_AUTHORIZED','production_admission':'DENIED'}
(out/'manifest.json').write_text(json.dumps(receipt,indent=2)+'\n',encoding='utf-8')
print('PI_M01_OWNER_OVERLAY_RECEIPT='+json.dumps(receipt,separators=(',',':')))
