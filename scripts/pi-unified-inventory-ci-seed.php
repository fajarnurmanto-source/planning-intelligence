<?php
declare(strict_types=1);
// Existing isolated CI bootstrap checks runner and database before any writes.
require __DIR__.'/pi-r93-ci-seed.php';
$root=(new \App\Services\Pi\Development\DocumentEvidenceReplay)->tenantArchiveRoot('ID-DIY-YOG',false,true);
$source=$temp.'/inventory-fixture.pdf';
// No engine inference needed to exercise browser discovery of durable jobs.
$kids=[];$objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>'];
for($i=3;$i<=11;$i++){
    $kids[]=$i.' 0 R';$objects[$i]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] /Resources << >> >>';
}
$objects[2]='<< /Type /Pages /Kids ['.implode(' ',$kids).'] /Count 9 >>';ksort($objects);
$pdf="%PDF-1.4\n";$offsets=[];
foreach($objects as $i=>$obj){$offsets[$i]=strlen($pdf);$pdf.="$i 0 obj\n$obj\nendobj\n";}
$xref=strlen($pdf);$pdf.="xref\n0 12\n0000000000 65535 f \n";
foreach($offsets as $offset)$pdf.=sprintf("%010d 00000 n \n",$offset);
$pdf.="trailer\n<< /Size 12 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
file_put_contents($source,$pdf);$sha=strtoupper(hash('sha256',$pdf));
$job=new \App\Services\Pi\Development\UnifiedPdfJob;$reserve=static function(int $bytes):void{};
$a=$job->start($root,$source,'QA-A',$sha,9,$reserve);
$b=$job->start($root,$source,'QA-B',$sha,9,$reserve);
echo "PI_INVENTORY_FIXTURE_CREATED=2\n";
