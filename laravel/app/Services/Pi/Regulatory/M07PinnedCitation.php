<?php
declare(strict_types=1);
namespace App\Services\Pi\Regulatory;

/** Exact previously observed public-copy witnesses only. No host allowlist expansion. */
final class M07PinnedCitation
{
    private const SHA = '1000d0b3b5b04e09ddb8ae08f0575be9e491447096f3ab1a303b78875dc6df0e';
    private const URL = 'https://bpbd.kalbarprov.go.id/files/PERMENDAGRI%20NOMOR%2017%20TAHUN%202026%20TTG%20PEDOMAN%20PENYUSUNAN%20APBD%202027.pdf';
    private const SOURCE = 'PERMENDAGRI-17-2026';
    private const WITNESSES = [
        ['UU-23-2014', 1, '795CF83421F2220612FFF47ECC7958CA10207995BEFDD747BA5DC5FB943D6FFB'],
        ['PP-12-2019', 1, 'EF92595EE506105E37C2AFBEB2F9A5904F19A94C91A8E68E800DED9D5C8D5E0E'],
        ['UU-39-2008', 1, '3BB2888DA9042D8C8E11F75BF4E1B8F80794B08F4C7B1620D8E257EB58E74D24'],
        ['UU-61-2024', 1, 'F3A1C379503553EA1CAAB8D7B4DCF6B3FD48E0815E2793687951958CC68C8E05'],
        ['UU-2-2022', 1, 'C84DB7038239E7861E89FFF4E31BB2988FF731B1800789A5BC064FF889788CC9'],
        ['PERPRES-149-2024', 2, 'A55EC465FB23D2089A9EE7135A5BF999DCA15150EAD488A5F0A6AFDC69C099C6'],
        ['PERMENDAGRI-9-2025', 2, '2F3BE25AEA40999353BA2FEE9B27FDAE2A3DEDAE8FCD2904BDD2A39FAD5C38DB']
    ];
    public static function matches(array $e):bool
    {
        if (($e['source_url']??null)!==self::URL
            || !is_string($e['source_sha256']??null) || strtolower($e['source_sha256'])!==self::SHA
            || ($e['from']??null)!==self::SOURCE || ($e['source_instrument_id']??null)!==self::SOURCE
            || ($e['relation_type']??null)!=='CITES_AS_BASIS'
            || ($e['status']??null)!=='SOURCE_TEXT_CANDIDATE'
            || ($e['observed_on']??null)!=='2026-12-17' || ($e['effective_on']??null)!=='2026-08-31'
            || !is_string($e['excerpt']??null)) return false;
        $hash=strtoupper(hash('sha256',$e['excerpt']));
        foreach(self::WITNESSES as [$to,$page,$expected]){
            if(($e['to']??null)===$to && ($e['source_locator']??null)==='PDF physical page '.$page
                && $hash===$expected && ($e['excerpt_sha256']??null)===$expected) return true;
        }
        return false;
    }
}
