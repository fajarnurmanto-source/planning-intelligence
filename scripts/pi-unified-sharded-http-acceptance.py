"""Actual authenticated upload and finalization of retained real engine observations.
CI only, no mock extraction; extraction has been qualified separately on shards.
"""
import hashlib,json,os,subprocess,time
from pathlib import Path
import requests
ROOT=Path(os.environ["RUNNER_TEMP"])
ORIGIN="http://127.0.0.1:19893"
PIN="836241DC4E412AC0798ECA3F9471F1B54A0A7A8F7B85CD7F4ACDEF9B30F895DD"
def main():
    assert os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("APP_ENV")=="testing"
    f=ROOT/"renstra.pdf";assert hashlib.sha256(f.read_bytes()).hexdigest().upper()==PIN
    s=requests.Session();s.headers.update({"Accept":"application/json","Origin":ORIGIN,"Referer":ORIGIN+"/regulatory-sources-r70b.html"})
    r=s.get(ORIGIN+"/api/auth/setup-status",timeout=15);r.raise_for_status();s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    r=s.post(ORIGIN+"/api/auth/login",json={"username":"r93_ci_operator","password":"R93-CI-Only-Password-Not-A-User-Secret!"},timeout=20);r.raise_for_status()
    r=s.get(ORIGIN+"/api/auth/setup-status",timeout=15);r.raise_for_status();s.headers["X-CSRF-TOKEN"]=r.json()["csrf"]
    with f.open("rb") as file:
        r=s.post(ORIGIN+"/api/document-evidence",data={"document_id":"QA-RENSTRA-FULL-SHARDED","extraction_scope":"NATIVE_DEFAULT"},files={"file":("renstra.pdf",file,"application/pdf")},timeout=120)
    assert r.status_code==202,r.text[:500];job=r.json()
    assert job["completed_pages"]==0 and job["physical_pages"]==124 and job["source_sha256"]==PIN
    subprocess.run(["php","scripts/pi-unified-shard-ci-import.php",job["job_id"]],check=True,timeout=180)
    url=ORIGIN+"/api/document-evidence/pdf-jobs/"+job["job_id"]
    r=s.get(url,timeout=60);r.raise_for_status();assert r.json()["completed_pages"]==124
    # Full real retained observations, independent of monolithic archive finalization.
    stream=url+"/structural-observations"
    r=s.get(stream,timeout=60);r.raise_for_status();manifest=r.json()
    assert manifest["source_sha256"]==PIN and manifest["completed_pages"]==124 and manifest["complete_document_scope"]
    assert manifest["numeric_admission"]==0 and manifest["production_admission"]=="DENIED"
    folder=next(Path(os.environ["LARAVEL_STORAGE_PATH"]).rglob(".pdf-job-"+job["job_id"]))
    digest=hashlib.sha256();pages=0
    with s.get(stream,params={"download":1},stream=True,timeout=120) as response:
        response.raise_for_status()
        assert "structural-observations.jsonl" in response.headers["Content-Disposition"]
        lines=response.iter_lines()
        line=next(lines);assert json.loads(line)==manifest;digest.update(line+b"\n")
        for segment in manifest["segments"]:
            raw=(folder/("batch-"+str(segment["start"])+".json")).read_bytes()
            assert len(raw)==segment["bytes"] and hashlib.sha256(raw).hexdigest().upper()==segment["sha256"]
            retained=json.loads(raw)
            for expected in retained["pages"]:
                line=next(lines);digest.update(line+b"\n")
                assert json.loads(line)=={"kind":"PAGE","observation":expected}
                pages+=1
            line=next(lines);digest.update(line+b"\n");end=json.loads(line)
            assert end=={"kind":"SEGMENT_END","start":segment["start"],"end":segment["end"],
                "checkpoint_sha256":segment["sha256"],"engine_versions":retained["engines"],
                "resource_advisories":retained["resource_advisories"]}
        footer=json.loads(next(lines))
        assert footer["schema"]=="PI_STRUCTURAL_OBSERVATION_STREAM_END_V1" and footer["completed_pages"]==pages==124
        assert footer["stream_sha256"]==digest.hexdigest().upper() and next(lines,None) is None
    print("PI_REAL_STRUCTURAL_STREAM="+json.dumps({"state":"PASS","pages":pages,"segments":len(manifest["segments"]),
        "observation_bytes":manifest["observation_bytes"],"stream_sha256":footer["stream_sha256"],"exact_retained_observations":True}),flush=True)
    t=time.monotonic();r=s.post(url,timeout=180);r.raise_for_status();b=r.json()
    assert b["schema"]=="PI_DOCUMENT_ARCHIVE_RECEIPT_V1" and b["source_sha256"]==PIN
    v=b["unified_pdf"];c=v["coverage"];assert c["selected_pages"]==list(range(1,125)) and c["complete_document_scope"] is True
    # Stream derived candidates and compare each ordered category against the
    # existing whole-document derivation on the same actual observations.
    catalogue_url=url+"/segmented-catalogue"
    digest=hashlib.sha256();observed={"FRAGMENT":[],"TABLE":[],"TABLE_HOLD":[]}
    domains={k:[] for k in ("planning","fiscal","performance","nomenclature")}
    segments=0
    with s.get(catalogue_url,params={"download":1},stream=True,timeout=180) as response:
        response.raise_for_status();assert "segmented-catalogue.jsonl" in response.headers["Content-Disposition"]
        lines=response.iter_lines();line=next(lines);header=json.loads(line);digest.update(line+b"\n")
        assert header["schema"]=="PI_SEGMENTED_CATALOGUE_STREAM_V1" and header["snapshot"]==manifest
        assert header["semantic_verification"]=="NOT_PERFORMED" and header["numeric_admission"]==0
        footer=None
        for line in lines:
            row=json.loads(line)
            if row.get("schema")=="PI_SEGMENTED_CATALOGUE_STREAM_END_V1":
                footer=row;assert next(lines,None) is None;break
            digest.update(line+b"\n");kind=row["kind"]
            if kind=="SEGMENT":segments+=1
            elif kind=="DOMAIN_CANDIDATE":domains[row["domain"]].append(row["record"])
            else:observed[kind].append(row[{"FRAGMENT":"record","TABLE":"table","TABLE_HOLD":"hold"}[kind]])
    assert footer and footer["stream_sha256"]==digest.hexdigest().upper() and footer["completed_pages"]==124
    assert segments==len(manifest["segments"])
    assert observed["FRAGMENT"]==b["catalogue"]["records"]
    assert observed["TABLE"]==c["tables"] and observed["TABLE_HOLD"]==c.get("table_holds",[])
    assert all(domains[k]==v["domain"][k] for k in domains)
    assert footer["counts"]=={"fragments":len(observed["FRAGMENT"]),"tables":len(observed["TABLE"]),
        "table_holds":len(observed["TABLE_HOLD"]),**{k:len(rows) for k,rows in domains.items()}}
    term="lingkungan hidup";expected=[x for x in observed["FRAGMENT"] if all(w in x["text"].lower() for w in term.split())]
    r=s.get(catalogue_url,params={"query":term,"limit":12},timeout=120);r.raise_for_status();search=r.json()
    assert expected and search["match_count"]==len(expected) and search["records"]==expected[:12] and search["complete_document_scope"]
    print("PI_SEGMENTED_CATALOGUE_REAL="+json.dumps({"state":"PASS_EXACT_LEGACY_PARITY","pages":124,"segments":segments,
        "counts":footer["counts"],"search_matches":len(expected),"stream_sha256":footer["stream_sha256"],"semantic_verification":"NOT_PERFORMED"}),flush=True)

    doc=ORIGIN+"/api/document-evidence/"+b["bundle_id"]
    r=s.get(doc+"?replay=1",timeout=180);r.raise_for_status();q=r.json();assert q["state"]=="RETAINED_OBSERVATION_REPLAY_MATCH" and q["unified_pdf"]==v
    r=s.get(doc+"/original",timeout=120);r.raise_for_status();assert hashlib.sha256(r.content).hexdigest().upper()==PIN
    # Verify the actual pathological source observation, not a fabricated grid.
    bad=json.loads(next((ROOT/"shards").rglob("observations-105.json")).read_text(encoding="utf8"))
    table=next(p for p in bad["pages"] if p["page"]==112)["blocks"][0]
    literal=[x["text"] for x in table["cells"] if x["text"].strip()]
    holds=c.get("table_holds",[])
    assert c.get("structural_coverage")=="PARTIAL_REVIEW_REQUIRED" and len(holds)==1,holds
    h=holds[0]
    assert h["page"]==112 and h["reason"]=="ENGINE_EXCESS_EMPTY_COLUMNS" and h["reported_columns"]==3835 and h["reported_cells"]==7662
    assert h["literal_cells"]==len(literal)==40
    held_records=[x for x in b["catalogue"]["records"] if x["kind"]=="pdf_engine_unverified_cell"]
    assert [x["text"] for x in held_records]==literal
    assert all(x["metadata"]["page"]==112 and x["metadata"]["structure_state"]=="STRUCTURE_REVIEW_REQUIRED" for x in held_records)
    assert all(t["locator"]!=h["locator"] for t in c["tables"])
    assert all(not x["locator"].startswith(h["locator"]+"/") for group in ("planning","fiscal","performance","nomenclature") for x in v["domain"][group])
    for workspace in ("regulatory","planning","fiscal","control","evaluation","superior"):
        r=s.get(ORIGIN+"/api/document-evidence/workspace",params={"bundle":b["bundle_id"],"workspace":workspace},timeout=60)
        r.raise_for_status();w=r.json()
        assert w["bundle_id"]==b["bundle_id"] and w["table_holds"]==holds and w["structural_coverage"]=="PARTIAL_REVIEW_REQUIRED"
        assert w["numeric_admission"]==0 and w["production_admission"]=="DENIED"
    print("PI_STRUCTURE_HOLD_WORKSPACES=6",flush=True)
    if os.environ.get("PI_NATIVE_GRID_PYTHON"):
        # Existing source, same tenant, explicitly selected known held page.
        original=s.get(doc+"/result",timeout=30);original.raise_for_status()
        assert hashlib.sha256(original.content).hexdigest().upper()==b["bundle_id"]
        r=s.get(doc+"/native-grid",params={"page":112},timeout=60);r.raise_for_status()
        g=r.json();assert g["schema"]=="PI_NATIVE_GRID_SUPPLEMENT_V1" and g["bundle_id"]==b["bundle_id"]
        assert g["state"]=="CANDIDATE_REVIEW_REQUIRED" and g["source_sha256"]==PIN and g["physical_page"]==112
        assert g["prior_holds"]==holds and g["replacement_authorized"] is False and g["numeric_admission"]==0 and g["production_admission"]=="DENIED"
        assert "native-grid-page-112.json" in r.headers["Content-Disposition"]
        tgrid=g["observation"]["tables"][0]
        assert (tgrid["rows"],tgrid["columns"],len(tgrid["cells"]),tgrid["assigned_words"],len(tgrid["warnings"]))==(22,50,1041,2185,5)
        assert g["geometry_checks"]==[{"logical_positions":1100,"covered_positions":1100,"uncovered_positions":0,
            "assigned_words":2185,"outside_words":0,"ambiguous_words":0,"boundary_crossing_words":5,
            "state":"GEOMETRY_CONTRACT_VERIFIED_NOT_SEMANTIC_ADMISSION"}]
        print("PI_NATIVE_GRID_CONTRACT_REAL="+json.dumps(g["geometry_checks"][0]),flush=True)
        assert s.get(doc+"/native-grid",params={"page":101},timeout=20).status_code==409
        viewer=requests.Session();viewer.headers.update({"Accept":"application/json","Origin":ORIGIN,"Referer":ORIGIN+"/login.html"})
        cap=viewer.get(ORIGIN+"/api/auth/setup-status",timeout=15);cap.raise_for_status();viewer.headers["X-CSRF-TOKEN"]=cap.json()["csrf"]
        login=viewer.post(ORIGIN+"/api/auth/login",json={"username":"r93_ci_viewer","password":"R93-CI-Viewer-Password-Not-A-Secret!"},timeout=20);login.raise_for_status()
        assert viewer.get(doc+"/native-grid",params={"page":112},timeout=20).status_code==403
        assert viewer.get(stream,timeout=20).status_code==403
        after=s.get(doc+"/result",timeout=30);after.raise_for_status();assert after.content==original.content
        print("PI_NATIVE_GRID_SUPPLEMENT_ACCEPTANCE="+json.dumps({"state":"PASS","page":112,"words":2185,"boundary_warnings":5,"scope_rejected":True,"viewer_denied":True,"archive_unchanged":True}),flush=True)

    print("PI_SHARDED_STRUCTURE_HOLD="+json.dumps({"page":112,"reported_columns":3835,"literal_cells_preserved":40,"domain_excluded":True}),flush=True)
    gold={"2.11.11.2.01.0004":("45",["1.404.846.250","1.433.420.823","1.469.801.043","1.507.998.813","1.556.381.718"]),"2.11.11.2.01.0008":("1",["24.480.000","24.977.923","25.611.863","26.277.474","27.120.565"]),"2.11.11.2.01.0011":("1",["365.211.500","372.639.902","382.097.503","392.027.603","404.605.487"])}
    expected={(code,2026+j,role,val) for code,(target,pagu) in gold.items() for j in range(5) for role,val in [("TARGET",target),("PAGU",pagu[j])]}
    observed={(x["code"],x["year"],x["role"],x["raw"].replace(" ","")) for x in v["domain"]["planning"] if x["page"]==101}
    assert expected<=observed,sorted(expected-observed)
    evidence={x["evidence_id"]:x["locator"] for x in b["catalogue"]["records"]}
    for group in ("planning","fiscal","performance","nomenclature"):
        assert all(evidence.get(x["evidence_id"])==x["locator"] for x in v["domain"][group])
    out=ROOT/"sharded-receipt";out.mkdir()
    (out/"store.json").write_text(json.dumps(b,ensure_ascii=False),encoding="utf8")
    (out/"replay.json").write_text(json.dumps(q,ensure_ascii=False),encoding="utf8")
    receipt={"state":"PASS_WITH_STRUCTURE_REVIEW_REQUIRED","scope":"124 original pages, independently extracted through identical adapter; CI-only retained checkpoint import; authenticated upload and finalization/replay; not sequential single-machine throughput","physical_pages":124,"source_sha256":PIN,"bundle_id":b["bundle_id"],"fragments":b["fragment_count"],"tables":len(c["tables"]),"engines":c["engines"],"selected_page101_matches":len(expected),"domain_counts":{k:len(v["domain"][k]) for k in ("planning","fiscal","performance","nomenclature")},"finalize_and_verify_seconds":round(time.monotonic()-t,2),"advisories":c["resource_advisories"],"table_holds":holds}
    (out/"summary.json").write_text(json.dumps(receipt,indent=2),encoding="utf8")
    print("PI_SHARDED_FULL_ACCEPTANCE="+json.dumps(receipt),flush=True)
if __name__=="__main__":main()
