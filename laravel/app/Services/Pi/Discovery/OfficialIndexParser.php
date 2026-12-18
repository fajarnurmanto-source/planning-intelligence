<?php
declare(strict_types=1);
namespace App\Services\Pi\Discovery;

use Symfony\Component\DomCrawler\Crawler;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;

/** Parse official publication indexes as candidates, never as admitted documents. */
final class OfficialIndexParser
{
    /** Resolve only explicit, passive PDF references in landing HTML. No scripts or external viewer execution. */
    public function landingPdfLinks(string $html,string $source,array $allowedHosts):array
    {
        if(strlen($html)>8000000)throw new \RuntimeException('LANDING_PAGE_SIZE_LIMIT');
        $out=[];
        foreach((new Crawler($html,$source))->filter('a[href],iframe[src],embed[src],object[data]') as $node){
            $attr=match(strtolower($node->tagName)){'a'=>'href','object'=>'data',default=>'src'};
            $href=trim($node->getAttribute($attr));
            if($href==='')continue;
            try{$u=UriResolver::resolve(new Uri($source),new Uri($href));}catch(\Throwable){continue;}
            if($u->getScheme()!=='https'||$u->getUserInfo()!==''||$u->getPort()!==null||!in_array(strtolower($u->getHost()),$allowedHosts,true)||!preg_match('~\.pdf$~i',$u->getPath()))continue;
            $out[(string)$u->withFragment('')]=strtolower($node->tagName);
            if(count($out)>=16)break;
        }
        return $out;
    }
    public function parse(string $html,string $source,array $allowedHosts,string $profile='IPKD'):array
    {
        if(strlen($html)>8000000||!class_exists(Crawler::class))throw new \RuntimeException('INDEX_PARSER_UNAVAILABLE_OR_LIMIT');
        $crawler=new Crawler($html,$source);
        $out=[];$seen=[];$tables=0;$rows=0;$recognized=0;$downloadLinks=0;$relevantRows=0;$headerShapes=[];
        foreach($crawler->filter('table') as $table){
            if(++$tables>100)throw new \RuntimeException('INDEX_TABLE_LIMIT');
            $t=new Crawler($table);
            $header=[];$indexYear=null;
            foreach($t->filter('tr') as $row){
                $rows++;
                $cells=[];
                foreach($row->childNodes as $node)if($node instanceof \DOMElement&&in_array(strtolower($node->tagName),['th','td'],true))$cells[]=$node;
                $texts=array_map(static fn(\DOMElement $c)=>trim(preg_replace('/\s+/u',' ',$c->textContent)??''),$cells);
                if(!$texts)continue;
                if(count(array_filter($texts,static fn($x)=>$x!==''))===1&&preg_match('/\ATahun\s+(20\d{2})\z/iu',trim(implode(' ',$texts)),$year)){$indexYear=(int)$year[1];$header=[];continue;}
                $lower=array_map(static function(string $text):string{
                    $text=mb_strtolower(trim(preg_replace('/[\s\p{Z}\x{200B}\x{FEFF}]+/u',' ',$text)??''));
                    return preg_replace('~\s*/\s*~u',' / ',$text)??$text;
                },$texts);
                // Report only known header tokens, not arbitrary page/user text.
                $shape=array_values(array_intersect($lower,['#','no','dokumen','unduh file','tanggal penetapan','tanggal unggah','tentang','deskripsi','jenis','tanggal','diunduh','file / url']));
                if(count($shape)>=2&&count($headerShapes)<12)$headerShapes[]=$shape;
                if(in_array('dokumen',$lower,true)&&in_array('unduh file',$lower,true)){
                    $header=array_flip($lower);$recognized++;continue;
                }
                if($profile==='IPKD_DETAIL'&&in_array('nama dokumen',$lower,true)&&in_array('kategori',$lower,true)&&in_array('tahun',$lower,true)&&in_array('tanggal',$lower,true)&&in_array('#',$lower,true)){
                    $header=array_flip($lower);$recognized++;continue;
                }
                if($profile==='IPKD_ACTION'&&in_array('aksi',$lower,true)&&(in_array('dokumen',$lower,true)||in_array('nama dokumen',$lower,true))){
                    $header=array_flip($lower);$recognized++;continue;
                }
                if($profile==='IPKD_BIMA'&&in_array('dokumen',$lower,true)&&in_array('upload',$lower,true)&&in_array('aksi',$lower,true)){
                    $header=array_flip($lower);$recognized++;continue;
                }
                if($profile==='IPKD_MEASUREMENT'&&in_array('nama file',$lower,true)&&in_array('tanggal penetapan',$lower,true)&&in_array('tanggal upload',$lower,true)&&in_array('lihat / download',$lower,true)){
                    $header=array_flip($lower);$recognized++;continue;
                }
                // OPD public download catalogue: explicit header contract, not arbitrary table scraping.
                if($profile==='PPID'&&in_array('tentang',$lower,true)&&in_array('file / url',$lower,true)&&in_array('tanggal',$lower,true)){
                    $header=array_flip($lower);$recognized++;continue;
                }
                $opd=$profile==='PPID'&&isset($header['tentang'],$header['file / url']);
                $detail=$profile==='IPKD_DETAIL'&&isset($header['nama dokumen'],$header['#']);
                $action=in_array($profile,['IPKD_ACTION','IPKD_BIMA'],true)&&isset($header['aksi']);
                $measurement=$profile==='IPKD_MEASUREMENT'&&isset($header['nama file'],$header['lihat / download']);
                $labelColumn=$detail?$header['nama dokumen']:($opd?($header['tentang']??-1):($header['dokumen']??$header['nama dokumen']??$header['nama file']??-1));
                if(!$header||!isset($texts[$labelColumn]))continue;
                $label=$texts[$labelColumn];
                if($opd&&!(new PublicationIdentityHints)->classify($label,$source)['type_candidates']&&!preg_match('/\b(?:sk\s+)?daftar informasi publik\b/iu',$label))continue;
                if($label===''||($profile==='IPKD_BIMA'&&!(new PublicationIdentityHints)->classify($label,$source)['type_candidates']&&!preg_match('/\b(?:konsideran|lampiran)\b.*\bperaturan daerah\b/iu',$label)))continue;
                $relevantRows++;
                $downloadCell=$cells[$detail?$header['#']:($action?$header['aksi']:($opd?($header['file / url']??-1):($header['unduh file']??$header['lihat / download']??-1)))]??null;
                if(!$downloadCell)continue;
                $links=(new Crawler($downloadCell))->filter('a[href]');
                foreach($links as $a){
                    $downloadLinks++;
                    if($action&&!in_array(mb_strtolower(trim($a->textContent)),$profile==='IPKD_BIMA'?['unduh']:['download'],true))continue;
                    $href=trim($a->getAttribute('href'));
                    if($href===''||str_starts_with($href,'#'))continue;
                    try{$uri=UriResolver::resolve(new Uri($source),new Uri($href));}catch(\Throwable){continue;}
                    if($uri->getScheme()!=='https'||$uri->getUserInfo()!==''||$uri->getPort()!==null||!in_array(strtolower($uri->getHost()),$allowedHosts,true))continue;
                    if($profile==='IPKD_BIMA'&&!preg_match('~^/home[0-9]+/download/[^/]+\.pdf$~i',$uri->getPath()))continue;
                    if($detail&&!preg_match('~^/ipkd/rincian/[a-z]+/[0-9]+/[^/]+\.html$~i',$uri->getPath()))continue;
                    if($opd&&!preg_match('~(?:\.pdf$|^/download/hit/[0-9]+(?:/|$))~i',$uri->getPath()))continue;
                    $url=(string)$uri->withFragment('');
                    $key=hash('sha256',$source."\0".($indexYear??'')."\0".$label."\0".$url."\0".json_encode($texts));
                    if(isset($seen[$key]))continue;
                    $seen[$key]=true;
                    $out[]=['id'=>$key,'index_url'=>$source,'label'=>$label,'url'=>$url,'declared_adoption_date'=>$texts[$header['tanggal penetapan']??$header['waktu penetapan']??-1]??null,'declared_upload_date'=>$texts[$header['tanggal unggah']??$header['waktu unggah']??$header['tanggal upload']??$header['upload']??-1]??null,'catalogue_date'=>($opd||$detail)?($texts[$header['tanggal']??-1]??null):null,'catalogue_year'=>$detail?($texts[$header['tahun']]??null):null,'candidate_kind'=>$detail?'DETAIL_PAGE':'PUBLICATION_LINK','measurement_year_hint'=>$measurement&&preg_match('~/ipkd/(20\d{2})/~',parse_url($source,PHP_URL_PATH)??'',$ym)?(int)$ym[1]:null,'index_sha256'=>hash('sha256',$html),'index_year'=>$indexYear,'identity_hints'=>(new PublicationIdentityHints)->classify($label,$url),'fiscal_year'=>null,'document_version'=>null,'state'=>'PUBLIC_LINK_FOUND','rights'=>'UNASSESSED'];
                    if(count($out)>2000)throw new \RuntimeException('INDEX_LINK_LIMIT');
                }
            }
        }
        if($profile==='IPKD_RESOURCE'){
            // Explicit source title and passive same-host PDF download endpoints; roles remain unverified.
            $heading=trim(preg_replace('/\s+/u',' ',$crawler->filter('h1')->count()?$crawler->filter('h1')->first()->text():'')??'');
            if(preg_match('/\bAPBD\b/iu',$heading)){
                $hash=hash('sha256',$html);
                foreach($crawler->filter('a[href]') as $anchor){
                    if(!preg_match('/\bunduh\b/iu',$anchor->textContent))continue;
                    try{$uri=UriResolver::resolve(new Uri($source),new Uri(trim($anchor->getAttribute('href'))))->withFragment('');}catch(\Throwable){continue;}
                    if($uri->getScheme()!=='https'||$uri->getUserInfo()!==''||$uri->getPort()!==null||!in_array(strtolower($uri->getHost()),$allowedHosts,true)||!preg_match('~\A/ipkd/v1/download/[0-9]+\z~D',$uri->getPath())||$uri->getQuery()!=='')continue;
                    $url=(string)$uri;$key=hash('sha256',$source."\0".$url);
                    if(isset($seen[$key]))continue;$seen[$key]=true;
                    $out[]=['id'=>$key,'index_url'=>$source,'label'=>$heading,'url'=>$url,'index_sha256'=>$hash,'index_year'=>null,'identity_hints'=>(new PublicationIdentityHints)->classify($heading,$url),'fiscal_year'=>null,'document_version'=>null,'candidate_kind'=>'PUBLICATION_LINK','state'=>'PUBLIC_LINK_FOUND','rights'=>'UNASSESSED'];
                    if(count($out)>2000)throw new \RuntimeException('INDEX_LINK_LIMIT');
                }
            }
        }
        if($profile==='RKPD_ARCHIVE_ACTION'){
            foreach($crawler->filter('tr') as $row){
                $cells=[];foreach($row->childNodes as $td)if($td instanceof \DOMElement&&in_array(strtolower($td->tagName),['td','th'],true))$cells[]=$td;
                if(count($cells)<2||count($cells)>5)continue;
                $label=trim(preg_replace('/\s+/u',' ',$cells[0]->textContent)??'');
                if(!preg_match('/\ARKPD\s+Tahun\s+(20\d{2})\z/iu',$label,$ym))continue;
                foreach($row->getElementsByTagName('a') as $anchor){
                    if(mb_strtolower(trim($anchor->textContent))!=='download')continue;
                    try{$u=UriResolver::resolve(new Uri($source),new Uri(trim($anchor->getAttribute('href'))))->withFragment('');}catch(\Throwable){continue;}
                    if($u->getScheme()!=='https'||$u->getUserInfo()!==''||$u->getPort()!==null||!in_array(strtolower($u->getHost()),$allowedHosts,true)||!preg_match('~\.pdf\z~i',$u->getPath()))continue;
                    $url=(string)$u;$key=hash('sha256',$source."\0".$label."\0".$url);if(isset($seen[$key]))continue;$seen[$key]=true;
                    $out[]=['id'=>$key,'index_url'=>$source,'label'=>$label,'url'=>$url,'index_sha256'=>hash('sha256',$html),'index_year'=>null,'catalogue_year'=>$ym[1],'identity_hints'=>(new PublicationIdentityHints)->classify($label,$url),'fiscal_year'=>null,'document_version'=>null,'candidate_kind'=>'PUBLICATION_LINK','state'=>'PUBLIC_LINK_FOUND','rights'=>'UNASSESSED'];
                    if(count($out)>200)throw new \RuntimeException('ARCHIVE_LINK_LIMIT');
                }
            }
        }
        if($profile==='JDIH_LOCAL_REGULATION'){
            if(parse_url($source,PHP_URL_HOST)!=='jdih.jogjakota.go.id'||!preg_match('~\A/home/produk_hukum/detail/[0-9]+\z~i',parse_url($source,PHP_URL_PATH)??''))throw new \RuntimeException('LOCAL_JDIH_SCOPE_HOLD');
            $titles=[];
            foreach($crawler->filter('tr') as $tr){
                $cells=[];foreach($tr->childNodes as $td)if($td instanceof \DOMElement&&in_array(strtolower($td->tagName),['td','th'],true))$cells[]=trim(preg_replace('/\s+/u',' ',$td->textContent)??'');
                if(count($cells)>=2&&mb_strtolower($cells[0])==='judul peraturan'){
                    $title=trim(implode(' ',array_slice($cells,1))," :\t\n\r");
                    if($title!=='')$titles[$title]=true;
                }
            }
            if(count($titles)===1){
                $title=array_key_first($titles);$hints=(new PublicationIdentityHints)->classify($title,$source);
                if($hints['type_candidates'])foreach($crawler->filter('a[href]') as $anchor){
                    if(!preg_match('/\A[a-zA-Z0-9_-]+\.pdf\z/i',trim($anchor->textContent)))continue;
                    try{$u=UriResolver::resolve(new Uri($source),new Uri(trim($anchor->getAttribute('href'))))->withFragment('');}catch(\Throwable){continue;}
                    if($u->getScheme()!=='https'||$u->getHost()!=='jdih.jogjakota.go.id'||$u->getUserInfo()!==''||$u->getPort()!==null||$u->getQuery()!==''||!preg_match('~\A/(?:index\.php/)?pages/download_file/[A-Za-z0-9_-]+/?\z|\A/asset/naskah/[A-Za-z0-9_-]+\.pdf\z~i',$u->getPath()))continue;
                    $url=(string)$u;$key=hash('sha256',$source."\0".$url);
                    if(isset($seen[$key]))continue;$seen[$key]=true;
                    $out[]=['id'=>$key,'index_url'=>$source,'label'=>$title,'url'=>$url,'index_sha256'=>hash('sha256',$html),'index_year'=>null,'identity_hints'=>$hints,'fiscal_year'=>null,'document_version'=>null,'candidate_kind'=>'PUBLICATION_LINK','state'=>'PUBLIC_LINK_FOUND','rights'=>'UNASSESSED'];
                    if(count($out)>4)throw new \RuntimeException('LOCAL_JDIH_LINK_AMBIGUITY_HOLD');
                }
            }
        }
        if($profile==='JDIH_BPK_REGULATION'){
            // Official metadata + an explicitly named PDF link. Never infer identity from a filename.
            if(parse_url($source,PHP_URL_HOST)!=='peraturan.bpk.go.id'||!preg_match('~\A/Details/[0-9]+/[^/]+\z~i',parse_url($source,PHP_URL_PATH)??''))throw new \RuntimeException('JDIH_METADATA_SCOPE_HOLD');
            $title=trim(preg_replace('/\s+/u',' ',$crawler->filter('h1')->count()?$crawler->filter('h1')->first()->text():'')??'');
            $hints=(new PublicationIdentityHints)->classify($title,$source);
            if($hints['type_candidates'])foreach($crawler->filter('a[href]') as $anchor){
                $label=trim($anchor->textContent);
                if(!preg_match('/(?:\.pdf$|\ADownload\z)/iu',$label))continue;
                try{$u=UriResolver::resolve(new Uri($source),new Uri(trim($anchor->getAttribute('href'))))->withFragment('');}catch(\Throwable){continue;}
                if($u->getScheme()!=='https'||$u->getHost()!=='peraturan.bpk.go.id'||$u->getUserInfo()!==''||$u->getPort()!==null||$u->getQuery()!==''||!preg_match('~\A/(?:Home/)?Download/[0-9]+/[^/]+\.pdf\z~i',$u->getPath()))continue;
                $url=(string)$u;$key=hash('sha256',$source."\0".$url);
                if(isset($seen[$key]))continue;$seen[$key]=true;
                $out[]=['id'=>$key,'index_url'=>$source,'label'=>$title,'url'=>$url,'index_sha256'=>hash('sha256',$html),'index_year'=>null,'identity_hints'=>$hints,'fiscal_year'=>null,'document_version'=>null,'candidate_kind'=>'PUBLICATION_LINK','state'=>'PUBLIC_LINK_FOUND','rights'=>'UNASSESSED'];
                if(count($out)>4)throw new \RuntimeException('JDIH_LINK_AMBIGUITY_HOLD');
            }
        }
        if(in_array($profile,['PPID','DIP'],true)){
            $hash=hash('sha256',$html);
            foreach($crawler->filter('a[href]') as $anchor){
                $label=trim(preg_replace('/\s+/u',' ',$anchor->textContent)??'');
                if($profile==='DIP'){
                    // A generic link is eligible only inside an explicitly titled single DIP list item.
                    $parent=$anchor->parentNode;
                    for($level=0;$level<3&&$parent instanceof \DOMElement&&strtolower($parent->tagName)!=='li';$level++)$parent=$parent->parentNode;
                    if(!$parent instanceof \DOMElement||strtolower($parent->tagName)!=='li'||$parent->getElementsByTagName('a')->length!==1)continue;
                    $label=trim(preg_replace('/\s+/u',' ',$parent->textContent)??'');
                    if(!preg_match('/\A(?:SK\s+)?Daftar Informasi Publik\s+(?:Tahun\s+)?20\d{2}(?:\s*\([^)]*\))?\z/iu',$label))continue;
                }
                if($label===''||strlen($label)>1000)continue;
                $href=trim($anchor->getAttribute('href'));
                if($href===''||str_starts_with($href,'#'))continue;
                try{$uri=UriResolver::resolve(new Uri($source),new Uri($href));}catch(\Throwable){continue;}
                if($uri->getScheme()!=='https'||$uri->getUserInfo()!==''||$uri->getPort()!==null||!in_array(strtolower($uri->getHost()),$allowedHosts,true))continue;
                // Explicitly labelled planning/fiscal/evaluation PDFs only.
                if(!preg_match('~(?:\.pdf$|^/download/hit/[0-9]+(?:/|$))~i',$uri->getPath()))continue;
                $url=(string)$uri->withFragment('');
                $hints=(new PublicationIdentityHints)->classify(str_replace(['-','_'],' ',$label),$url);
                if(!$hints['type_candidates']&&!preg_match('/\b(?:sk\s+)?daftar informasi publik\b/iu',$label))continue;
                $key=hash('sha256',$source."\0".$label."\0".$url);
                if(isset($seen[$key]))continue;
                $seen[$key]=true;
                $out[]=['id'=>$key,'index_url'=>$source,'label'=>$label,'url'=>$url,'declared_adoption_date'=>null,'declared_upload_date'=>null,'index_sha256'=>$hash,'index_year'=>null,'identity_hints'=>$hints,'fiscal_year'=>null,'document_version'=>null,'state'=>'PUBLIC_LINK_FOUND','rights'=>'UNASSESSED'];
                if(count($out)>2000)throw new \RuntimeException('INDEX_LINK_LIMIT');
            }
        }
        return ['state'=>$out?'DISCOVERY_CANDIDATES':'INDEX_SCHEMA_OR_EMPTY_HOLD','candidates'=>$out,'diagnostics'=>['bytes'=>strlen($html),'tables'=>$tables,'rows'=>$rows,'recognized_headers'=>$recognized,'header_shapes'=>$headerShapes,'relevant_rows'=>$relevantRows,'download_links'=>$downloadLinks,'anchors'=>$crawler->filter('a[href]')->count()],'index_sha256'=>hash('sha256',$html),'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
}
