"""Compare official workbook physical cells and merge ranges using independent XML.
No formula execution, no redistribution of the original or extracted texts."""
import pathlib, subprocess, sys, json, hashlib
root=pathlib.Path(sys.argv[1])
sources=[
 ("HSS-KOMINFO-RENJA-2021","https://opendata.hulusungaiselatankab.go.id/dataset/9fa1b154-d948-43c7-a38d-11cba7f88361/resource/1a6fa314-1f65-448a-a9ad-3001e42f235c/download/evaluasi-renja-dinas-komunikasi-dan-informatika.xlsx"),
 ("HSS-KOMINFOSAN-RKPD-2025","https://opendata.hulusungaiselatankab.go.id/dataset/9fa1b154-d948-43c7-a38d-11cba7f88361/resource/aa23fea7-6ffa-44e0-a1a3-4f40cecc1e2d/download/evaluasi-rkpd-dinas-komunikasi-informatika-statistik-dan-persandian.xlsx")]
passed=0
for name,url in sources:
    p=root/(name+'.xlsx')
    out=dict(id=name,url=url,state='EXTERNAL_SOURCE_HOLD',numeric_admission=0,production_admission='DENIED')
    try:
        r=subprocess.run(['curl','--fail','--silent','--show-error','--proto','=https','--connect-timeout','10','--max-time','45','--max-filesize','16777216','-o',str(p),'--write-out','%{http_code}',url],capture_output=True,timeout=55)
        out.update(http=r.stdout.decode(errors='replace'),curl_exit=r.returncode)
        if r.returncode or not p.is_file():continue
        with p.open('rb') as f:magic=f.read(4)
        if magic!=b'PK\x03\x04':out['state']='SOURCE_FORMAT_HOLD';continue
        sha=hashlib.file_digest(p.open('rb'),'sha256').hexdigest().upper()
        out.update(sha256=sha,bytes=p.stat().st_size,state='INDEPENDENT_REFERENCE_HOLD')
        q=subprocess.run([sys.executable,'scripts/pi-office-independent-reference.py',str(p)],capture_output=True,timeout=45)
        if q.returncode or len(q.stdout)>16000000:continue
        expected=json.loads(q.stdout)
        if expected['sha256']!=sha:out['state']='SOURCE_PIN_HOLD';continue
        merges=sum(len(x) for x in expected['merged_ranges'].values())
        out.update(expected=len(expected['records']),expected_merges=merges,state='PI_ENGINE_HOLD')
        q=subprocess.run(['php','-r','require "laravel/vendor/autoload.php"; try{$r=(new App\Services\Pi\Development\DocumentEvidenceCatalogue)->read("OFFICE-REAL",$argv[1],$argv[2]);echo json_encode($r,JSON_THROW_ON_ERROR);}catch(Throwable $e){fwrite(STDERR,$e->getMessage());exit(1);}',str(p),sha],capture_output=True,timeout=60)
        if q.returncode or len(q.stdout)>24000000:
            code=q.stderr.decode(errors='replace').strip()
            if code.startswith('PI_') and len(code)<150:out['engine_hold']=code
            continue
        r=json.loads(q.stdout)
        actual={x['locator']:x['text_sha256'] for x in r['records']}
        ranges={name:[m['range'] for m in s['merged_ranges']] for name,s in r['coverage']['sheets'].items()}
        out.update(actual=len(actual),exact=sum(actual.get(k)==v for k,v in expected['records'].items()),missing=len(expected['records'].keys()-actual.keys()),extra=len(actual.keys()-expected['records'].keys()),merge_ranges_match=ranges==expected['merged_ranges'],sheet_count=len(ranges),formula_cells=sum(bool(x['metadata'].get('formula_present')) for x in r['records']))
        if actual==expected['records'] and ranges==expected['merged_ranges'] and merges>0 and r['production_admission']=='DENIED':
            out['state']='EXACT_COMPLEX_OFFICE_SCOPE_PASS';passed+=1
        else:out['state']='COMPLEX_SCOPE_HOLD'
    except (OSError,ValueError,KeyError,subprocess.TimeoutExpired):
        out['state']='ACQUISITION_OR_REFERENCE_HOLD'
    finally:
        p.unlink(missing_ok=True)
        print('PI_COMPLEX_OFFICE='+json.dumps(out,separators=(',',':')),flush=True)
    if passed:break
print('PI_COMPLEX_OFFICE_SUMMARY='+json.dumps(dict(passed=passed,semantic_accuracy='NOT_ASSESSED',numeric_admission=0,production_admission='DENIED')),flush=True)
if not passed:sys.exit(1)
