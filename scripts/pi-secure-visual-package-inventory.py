"""Inventory an isolated solved package. Never installs, downloads or certifies security."""
import argparse
import hashlib
import importlib.metadata as metadata
import json
from pathlib import Path
import shutil
import sys

def sha(p):
    with p.open('rb') as f:
        return hashlib.file_digest(f,'sha256').hexdigest()

def inventory(root, predicate):
    return [{'path':p.relative_to(root).as_posix(),'bytes':p.stat().st_size,'sha256':sha(p)}
            for p in sorted(root.rglob('*')) if p.is_file() and predicate(p)]

def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('--package',type=Path,required=True)
    parser.add_argument('--poppler',type=Path,required=True)
    a=parser.parse_args(); root=a.package.resolve(); repo=Path(__file__).resolve().parent.parent
    expected=json.loads((repo/'qualification/core-completion-20261205/windows/qualification.json').read_text())
    for m in expected['models']:
        if sha(root/'tessdata'/m['name']).upper()!=m['sha256']:
            raise RuntimeError('PI_MODEL_PIN_HOLD:'+m['name'])
    if sha(root/'tessdata/configs/tsv').upper()!='59D079BB75D8B3D7C839A3564580CB559E362C93A9D70F234E421C0C3E767E04':
        raise RuntimeError('PI_TSV_PIN_HOLD')
    distributions={d.metadata['Name'].lower():d.version for d in metadata.distributions()}
    if distributions!={'pip':distributions.get('pip'),'numpy':'2.5.5','opencv-python-headless':'4.14.0.94'}:
        raise RuntimeError('PI_PYTHON_PACKAGE_SCOPE_HOLD')
    # Keep original package legal texts with package attribution, outside ignored binary cache.
    legal=root/'licenses'; legal.mkdir(exist_ok=True)
    conda=[]
    archives=[]
    for p in sorted((root/'native/conda-meta').glob('*.json')):
        d=json.loads(p.read_text()); conda.append({k:d.get(k) for k in ('name','version','build','channel','url','sha256','md5','license','depends')})
        package=d['name']+'-'+d['version']+'-'+d['build']
        from urllib.parse import urlparse
        uri=urlparse(d['url'])
        archive=root/'solver-root/pkgs/https'/uri.netloc/uri.path.lstrip('/')
        actual=sha(archive)
        if actual!=d['sha256']:
            raise RuntimeError('PI_NATIVE_ARCHIVE_SHA256_HOLD:'+package)
        archives.append({'name':package,'url':d['url'],'sha256':actual,'bytes':archive.stat().st_size})
        matches=list((root/'solver-root/pkgs/https/conda.anaconda.org/conda-forge').glob('*/'+package+'/info/licenses'))
        for source in matches:
            shutil.copytree(source,legal/package,dirs_exist_ok=True)
    for name in ('numpy','opencv-python-headless'):
        d=metadata.distribution(name)
        for f in d.files or []:
            if 'license' in str(f).lower() or 'notice' in str(f).lower():
                source=Path(d.locate_file(f))
                if source.is_file():
                    dest=legal/name/Path(str(f));dest.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(source,dest)
    result={'schema':'PI_SECURE_VISUAL_PACKAGE_INVENTORY_V1','security_state':'EXTERNAL_PACKAGE_SECURITY_HOLD',
        'python':{'version':sys.version,'executable':str(Path(sys.executable).resolve()),'sha256':sha(Path(sys.executable)),'packages':distributions},
        'conda_packages':conda,'verified_native_archives':archives,'native_files':inventory(root/'native',lambda p:p.suffix.lower() in ('.dll','.exe','.pyd')),
        'python_native_files':inventory(Path(sys.prefix),lambda p:p.suffix.lower() in ('.dll','.exe','.pyd')),
        'renderer_files':inventory(a.poppler,lambda p:True),'models_and_config':inventory(root/'tessdata',lambda p:True),
        'wheel_archives':inventory(root/'wheelhouse',lambda p:True),'licenses':inventory(legal,lambda p:True),
        'adapters':[{'path':str(p.relative_to(repo)),'sha256':sha(p)} for p in (repo/'scripts/pi-raster-grid.py',repo/'scripts/pi-raster-cell-ocr.py',repo/'laravel/app/Services/Pi/Development/VisualDocumentEvidence.php')],
        'numeric_admission':0,'production_admission':'DENIED'}
    (root/'inventory.json').write_text(json.dumps(result,indent=2),encoding='utf-8')
    print(json.dumps({k:len(result[k]) for k in ('conda_packages','native_files','python_native_files','renderer_files','models_and_config','licenses')}))

if __name__=='__main__':main()
