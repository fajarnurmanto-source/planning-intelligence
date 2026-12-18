import { useEffect, useState } from 'react'

// Developer-only inspection of existing parsing records. No admission authorization is implemented.
type DocumentRow = { id: string; title: string; original_name: string; latest_version_id: string | null }
type VersionRow = { id: string; version_number: number; version_label?: string | null; sha256: string }
type RunRow = { id: string; status: string; created_at?: string; run_fingerprint?: string }
type UnitRow = {
  id: string; document_version_id: string; parsing_run_id: string; unit_type: string;
  sequence_index: number; page_start?: number | null; page_end?: number | null;
  locator?: unknown; structural_path?: unknown; section_path?: unknown;
  normalized_text?: string | null; raw_text?: string | null;
  content_sha256?: string | null; unit_fingerprint?: string | null
}
async function getJson<T>(path: string): Promise<T> {
  const response = await fetch(path, { credentials: 'same-origin', cache: 'no-store' })
  if (!response.ok) throw new Error(`HTTP ${response.status}: ${path}`)
  return await response.json() as T
}
function show(v: unknown): string {
  if (v == null) return '-'
  if (typeof v === 'string') return v
  return JSON.stringify(v)
}
const pane: React.CSSProperties = { padding: 14, border: '1px solid #bcc5cf', borderRadius: 8, marginBottom: 12 }
const muted: React.CSSProperties = { color: '#586474', overflowWrap: 'anywhere' }

export default function EvidenceWorkbench() {
  const [documents, setDocuments] = useState<DocumentRow[]>([])
  const [documentId, setDocumentId] = useState('')
  const [versions, setVersions] = useState<VersionRow[]>([])
  const [versionId, setVersionId] = useState('')
  const [runs, setRuns] = useState<RunRow[]>([])
  const [runId, setRunId] = useState('')
  const [units, setUnits] = useState<UnitRow[]>([])
  const [filter, setFilter] = useState('')
  const [kind, setKind] = useState('ALL')
  const [error, setError] = useState('')
  const [pending, setPending] = useState(false)
  const [offset, setOffset] = useState(0)
  const [hasMore, setHasMore] = useState(false)
  const [expanded, setExpanded] = useState<string | null>(null)
  const limit = 200

  useEffect(() => {
    let live = true
    setPending(true); setError('')
    getJson<DocumentRow[]>('/api/documents').then(data => {
      if (live) { setDocuments(data); setDocumentId(data[0]?.id ?? '') }
    }).catch(e => { if (live) setError(String(e)) })
      .finally(() => { if (live) setPending(false) })
    return () => { live = false }
  }, [])

  useEffect(() => {
    let live = true
    setVersions([]); setVersionId(''); setRuns([]); setRunId(''); setUnits([]); setOffset(0); setHasMore(false)
    if (documentId) getJson<VersionRow[]>(`/api/documents/${encodeURIComponent(documentId)}/versions`)
      .then(data => { if (live) { setVersions(data); setVersionId(data[data.length - 1]?.id ?? '') } })
      .catch(e => { if (live) setError(String(e)) })
    return () => { live = false }
  }, [documentId])

  useEffect(() => {
    let live = true
    setRuns([]); setRunId(''); setUnits([]); setOffset(0); setHasMore(false)
    if (versionId) getJson<RunRow[]>(`/api/document-versions/${encodeURIComponent(versionId)}/parsing-runs`)
      .then(data => {
        if (live) {
          setRuns(data)
          setRunId(data.find(r => r.status === 'SUCCEEDED')?.id ?? '')
        }
      }).catch(e => { if (live) setError(String(e)) })
    return () => { live = false }
  }, [versionId])

  useEffect(() => {
    let live = true
    setUnits([]); setOffset(0); setHasMore(false); setExpanded(null)
    if (!runId) return () => { live = false }
    setPending(true); setError('')
    getJson<UnitRow[]>(`/api/parsing-runs/${encodeURIComponent(runId)}/source-units?offset=0&limit=${limit}`)
      .then(data => {
        if (!live) return
        const scoped = data.filter(u => u.document_version_id === versionId && u.parsing_run_id === runId)
        if (scoped.length !== data.length) throw new Error('SOURCE_IDENTITY_MISMATCH')
        setUnits(scoped); setOffset(scoped.length); setHasMore(data.length === limit)
      }).catch(e => { if (live) setError(String(e)) })
      .finally(() => { if (live) setPending(false) })
    return () => { live = false }
  }, [runId, versionId])

  async function more() {
    if (!runId || pending) return
    setPending(true); setError('')
    try {
      const data = await getJson<UnitRow[]>(`/api/parsing-runs/${encodeURIComponent(runId)}/source-units?offset=${offset}&limit=${limit}`)
      if (data.some(u => u.document_version_id !== versionId || u.parsing_run_id !== runId)) throw new Error('SOURCE_IDENTITY_MISMATCH')
      setUnits(previous => [...previous, ...data]); setOffset(previous => previous + data.length)
      setHasMore(data.length === limit)
    } catch (e) { setError(String(e)) }
    finally { setPending(false) }
  }

  const types = [...new Set(units.map(u => u.unit_type))].sort()
  const shown = units.filter(u => (kind === 'ALL' || u.unit_type === kind) &&
    [u.normalized_text, u.raw_text, u.unit_type, show(u.locator)].join(' ').toLowerCase().includes(filter.toLowerCase()))
  return <section>
    <h2>Evidence Inspection</h2>
    <div style={{ ...pane, borderColor: '#a37128' }}>
      <strong>INSPECTION ONLY — PRODUCTION DENIED</strong>
      <p style={{ marginBottom: 0 }}>Ini adalah penampil data parsing, bukan pemeriksaan admission sah. Ledger admission belum dipasang; tidak ada SourceUnit di sini yang otomatis memenuhi syarat temuan produksi.</p>
    </div>
    <p style={muted}>Mode pengembangan lokal. Jalur API saat ini harus diberi autentikasi dan otorisasi server sebelum boleh diakses dari jaringan bersama atau dipakai untuk dokumen sensitif.</p>
    <div className="gridform">
      <label>Dokumen<select aria-label="Dokumen" value={documentId} onChange={e => setDocumentId(e.target.value)}>
        {!documents.length && <option value="">Tidak ada dokumen</option>}
        {documents.map(d => <option key={d.id} value={d.id}>{d.title || d.original_name}</option>)}
      </select></label>
      <label>Versi<select aria-label="Versi" value={versionId} onChange={e => setVersionId(e.target.value)}>
        {!versions.length && <option value="">Belum ada versi</option>}
        {versions.map(v => <option key={v.id} value={v.id}>Versi {v.version_number} {v.version_label || ''}</option>)}
      </select></label>
      <label>Parsing sukses<select aria-label="Parsing run" value={runId} onChange={e => setRunId(e.target.value)}>
        {!runs.some(r => r.status === 'SUCCEEDED') && <option value="">Belum ada parsing sukses</option>}
        {runs.filter(r => r.status === 'SUCCEEDED').map(r => <option key={r.id} value={r.id}>{r.id.slice(0, 8)} · SUCCEEDED</option>)}
      </select></label>
    </div>
    {error && <div role="alert" style={{ ...pane, borderColor: '#b91c1c' }}>Gagal membaca evidence: {error}</div>}
    <div style={{ ...pane, ...muted }}><strong>DocumentVersion</strong>: {versionId || '-'}<p><strong>ParsingRun</strong>: {runId || '-'} · {units.length} unit dimuat {hasMore ? '(masih ada halaman berikutnya)' : ''}</p></div>
    <div className="gridform">
      <label>Cari teks<input aria-label="Cari SourceUnit" value={filter} onChange={e => setFilter(e.target.value)} placeholder="Ketik isi dokumen…"/></label>
      <label>Tipe unit<select aria-label="Tipe SourceUnit" value={kind} onChange={e => setKind(e.target.value)}>
        <option value="ALL">Semua tipe</option>{types.map(t => <option key={t} value={t}>{t}</option>)}
      </select></label>
      <button type="button" onClick={() => {setFilter('');setKind('ALL')}}>Reset filter</button>
    </div>
    <p>{shown.length} unit terlihat dari {units.length} unit yang sudah dimuat.</p>
    {shown.map(u => <article key={u.id} style={pane}>
      <strong>{u.unit_type} · #{u.sequence_index} · halaman {u.page_start ?? '-'}</strong>
      <pre style={{ whiteSpace: 'pre-wrap', overflowWrap: 'anywhere', maxHeight: 160, overflowY: 'auto' }}>{u.normalized_text || u.raw_text || '(unit struktural tanpa teks)'}</pre>
      <button type="button" onClick={() => setExpanded(expanded === u.id ? null : u.id)}>{expanded === u.id ? 'Tutup provenance' : 'Lihat provenance'}</button>
      {expanded === u.id && <div style={muted}>
        <p><strong>Unit ID:</strong> {u.id}</p><p><strong>Locator:</strong> {show(u.locator)}</p>
        <p><strong>Structural path:</strong> {show(u.structural_path)}</p><p><strong>Section path:</strong> {show(u.section_path)}</p>
        <p><strong>Content SHA256:</strong> {u.content_sha256 ?? '-'}</p><p><strong>Fingerprint:</strong> {u.unit_fingerprint ?? '-'}</p>
        <p><strong>Admission:</strong> DENIED — ADMISSION_LEDGER_NOT_INSTALLED</p>
      </div>}
    </article>)}
    {hasMore && <button type="button" onClick={more} disabled={pending}>Muat 200 unit berikutnya</button>}
    {pending && <p role="status">Memuat data…</p>}
  </section>
}
