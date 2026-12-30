<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use Symfony\Component\Process\Process;
use RuntimeException;

final class M10NativeReconciliation
{
    public const PDF_SHA='04999c70b891d985c23149227e5d90c244981ca8c5a145133f785f55cc03962e';
    private static function decimal(mixed $v):?string
    {
        if(!is_string($v)&&!is_int($v)&&!is_float($v))return null;
        if(is_float($v)&&!is_finite($v))return null;
        if(!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d{1,4}))?$/D',trim((string)$v),$m)||($m[2].($m[3]??''))==='')return null;
        $digits=ltrim($m[2].($m[3]??''),'0');if($digits==='')return '0';
        $exp=(int)($m[4]??0)-strlen($m[3]??'');
        $short=rtrim($digits,'0');$exp+=strlen($digits)-strlen($short);
        return ($m[1]==='-'?'-':'').$short.'e'.$exp;
    }
    public static function compare(array $a,array $b):string
    {
        $fields=['indicator','region','period','unit','definition'];
        foreach([$a,$b] as $x)foreach(array_merge($fields,['origin','locator']) as $k)if(empty($x[$k]))return 'HOLD_METADATA';
        foreach($fields as $k)if($a[$k]!==$b[$k])return 'NOT_COMPARABLE';
        $x=self::decimal($a['value']??null);$y=self::decimal($b['value']??null);if($x===null||$y===null)return 'HOLD_VALUE';
        if($x!==$y)return 'CONFLICT';return $a['origin']===$b['origin']?'DUPLICATE_ORIGIN':'HOLD_INDEPENDENCE';
    }
    private static function page(string $pdf,int $n):string
    {
        $bin=getenv('PI_VISUAL_PDFTOTEXT')?:getenv('PI_PDFTOTEXT')?:'pdftotext';
        $p=new Process([$bin,'-f',(string)$n,'-l',(string)$n,'-layout','-enc','UTF-8',$pdf,'-']);$p->setTimeout(45);$p->mustRun();
        $t=$p->getOutput();if(strlen($t)>4000000||!mb_check_encoding($t,'UTF-8'))throw new RuntimeException('PDF text HOLD');return $t;
    }
    public static function run(string $pdf):array
    {
        if(!is_file($pdf)||!hash_equals(self::PDF_SHA,hash_file('sha256',$pdf)))throw new RuntimeException('PDF identity HOLD');
        $a=self::page($pdf,76);$b=self::page($pdf,378);
        if(!preg_match('/Jumlah\s+203\.748\s+12\.551\s+216\.299[^\r\n]*?94,2\s+5,8\s+70,56/u',$a)||!preg_match('/Persen\s+5,8\s+5,42\s*[–-]\s*5,80/u',$b)||hash_file('sha256',$pdf)!==self::PDF_SHA)throw new RuntimeException('Baseline evidence HOLD');
        $base=['indicator'=>'TPT','region'=>'3471','period'=>'2024','unit'=>'Persen','definition'=>'TPT annual Sakernas baseline','origin'=>'BPS Sakernas 2024','value'=>'5.8','locator'=>'RPJMD p76 Tabel 30'];
        $repeat=array_replace($base,['locator'=>'RPJMD p378 Tabel 183']);
        $tests=[[$repeat,'DUPLICATE_ORIGIN'],[array_replace($repeat,['value'=>'5.9']),'CONFLICT'],[array_replace($repeat,['period'=>'2025']),'NOT_COMPARABLE'],[array_replace($repeat,['definition'=>'other']),'NOT_COMPARABLE'],[array_replace($repeat,['origin'=>'']),'HOLD_METADATA'],[array_replace($repeat,['origin'=>'unverified other']),'HOLD_INDEPENDENCE']];
        foreach($tests as [$row,$expected])if(self::compare($base,$row)!==$expected)throw new RuntimeException('Reconciliation rule HOLD');
        return ['actual_same_document'=>self::compare($base,$repeat),'records'=>[$base,$repeat],'pdf_sha256'=>self::PDF_SHA,'synthetic_tests'=>6,'cross_source_equivalence'=>'NOT_ESTABLISHED','numeric_admission'=>0];
    }
}
