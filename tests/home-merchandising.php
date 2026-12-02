<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/home-merchandising.php';
$checks=0;
function home_check(bool $condition): void {
    global $checks;
    if (!$condition) throw new RuntimeException('Home campaign check failed.');
    $checks++;
}
$now=new DateTimeImmutable('2026-11-30T12:00:00+08:00');
foreach (['',null,[],true,'tomorrow','2026-12-01','2026-12-01T12:00:00','2026-02-30T12:00:00+08:00'] as $input) {
    $sale=home_flash_sale(['flash_sale_ends_at'=>$input],$now);
    home_check($sale['status']==='coming-soon'&&$sale['deadline']==='');
}
$sale=home_flash_sale(['flash_sale_ends_at'=>'2026-12-01T12:00:00+08:00','flash_sale_label'=>'Upcoming offer'],$now);
home_check($sale['status']==='active');
home_check($sale['deadline']==='2026-12-01T12:00:00+08:00');
home_check($sale['label']==='Upcoming offer');
home_check(str_contains($sale['end_label'],'PHT'));
home_check($sale['server_now']==='2026-11-30T12:00:00+08:00');
$sale=home_flash_sale(['flash_sale_ends_at'=>'2026-11-30T12:00:00+08:00'],$now);
home_check($sale['status']==='ended');
$sale=home_flash_sale(['flash_sale_ends_at'=>'2026-11-30T03:59:59Z'],$now);
home_check($sale['status']==='ended');
$sale=home_flash_sale(['flash_sale_ends_at'=>'2026-11-30T05:00:00Z'],$now);
home_check($sale['status']==='active');
home_check(str_contains($sale['end_label'],'1:00 PM'));
$campaign=['flash_sale_starts_at'=>'2026-12-02T00:00:00+08:00','flash_sale_ends_at'=>'2026-12-12T23:59:00+08:00'];
foreach ([
    '2026-12-01T23:59:59+08:00'=>'scheduled',
    '2026-12-02T00:00:00+08:00'=>'active',
    '2026-12-06T12:00:00+08:00'=>'active',
    '2026-12-12T23:58:59+08:00'=>'active',
    '2026-12-12T23:59:00+08:00'=>'ended',
    '2026-12-13T00:00:00+08:00'=>'ended',
] as $instant=>$expected) {
    $sale=home_flash_sale($campaign,new DateTimeImmutable($instant));
    home_check($sale['status']===$expected);
    home_check($sale['starts_at']===$campaign['flash_sale_starts_at']&&$sale['deadline']===$campaign['flash_sale_ends_at']);
}
home_check(home_flash_sale($campaign,new DateTimeImmutable('2026-12-01T16:00:00Z'))['status']==='active');
$sale=home_flash_sale($campaign,$now);
home_check(str_contains($sale['start_label'],'Dec 2, 2026')&&str_contains($sale['start_label'],'12:00 AM')&&str_ends_with($sale['start_label'],'PHT'));
home_check(str_contains($sale['end_label'],'Dec 12, 2026')&&str_contains($sale['end_label'],'11:59 PM')&&str_ends_with($sale['end_label'],'PHT'));
home_check(str_contains($sale['start_label'],'·'));
foreach ([[],true,'tomorrow','2026-02-30T00:00:00+08:00','2026-12-02T00:00:00','2026-12-12T23:59:00+08:00','2026-12-13T00:00:00+08:00'] as $start) {
    $sale=home_flash_sale(array_replace($campaign,['flash_sale_starts_at'=>$start]),$now);
    home_check($sale['status']==='coming-soon'&&$sale['starts_at']===''&&$sale['deadline']==='');
}
echo $checks." home campaign checks passed; no database access.\n";
