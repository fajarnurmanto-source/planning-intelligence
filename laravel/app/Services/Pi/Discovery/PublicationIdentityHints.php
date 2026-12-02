<?php
declare(strict_types=1);
namespace App\Services\Pi\Discovery;

/** Label hints are never promoted to content-verified identity. */
final class PublicationIdentityHints
{
    public function classify(string $label,string $url):array
    {
        $s=mb_strtolower($label);
        $types=['KUA'=>'\bkua\b|kebijakan umum (?:anggaran|apbd)','PPAS'=>'\bppas\b|prioritas dan plafon anggaran','RPJMD'=>'\brpjmd\b|rencana pembangunan jangka menengah daerah','RKPD'=>'\brkpd\b|rencana kerja pemerintah daerah','RENJA'=>'\brenja\b|rencana kerja perangkat daerah','RENSTRA'=>'\brenstra\b|rencana strategis','DIP'=>'\bdaftar informasi publik\b','RKA'=>'\brka\b','DPA'=>'\bdpa\b','LKPD'=>'\blkpd\b|laporan keuangan pemerintah daerah','APBD'=>'\bapbd\b|anggaran pendapatan dan belanja daerah','LRA'=>'\blra\b|laporan realisasi anggaran','LPPD'=>'\blppd\b|laporan penyelenggaraan pemerintah(?:an)? daerah','LAKIP'=>'\blakip\b|\blkjip\b|laporan akuntabilitas','RUP'=>'\brup\b|rencana umum pengadaan'];
        $hits=[];foreach($types as $type=>$pattern)if(preg_match('~'.$pattern.'~u',$s))$hits[]=$type;
        // A KUA/PPAS title can legitimately contain APBD; do not collapse KUA and PPAS.
        if(in_array('KUA',$hits,true)||in_array('PPAS',$hits,true))$hits=array_values(array_diff($hits,['APBD']));
        $hint=mb_strtolower($label.' '.rawurldecode(parse_url($url,PHP_URL_PATH)??''));
        return ['type_candidates'=>$hits,'version_hint'=>preg_match('/\bperubahan\b|\bp-ppas\b|\bp-kua\b/u',$hint)?'AMENDMENT_CANDIDATE':'UNRESOLVED','label_year_hints'=>array_values(array_unique(preg_match_all('/\b20\d{2}\b/u',$label,$m)?$m[0]:[])),'identity_state'=>'LABEL_HINT_ONLY','annex_hint'=>(bool)preg_match('/\blampiran\b/u',$hint)];
    }
}
