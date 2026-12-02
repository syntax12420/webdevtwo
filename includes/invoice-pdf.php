<?php
declare(strict_types=1);

/**
 * Small, offline PDF renderer for saved order invoices. Uses the bundled OFL
 * Noto Sans TrueType font, a Type0/CID font and a Unicode extraction map.
 * No HTML, JavaScript, external URLs or account-provided font data is executed.
 */
final class CustomerInvoicePdf
{
    private string $font;
    private array $tables=[];
    private int $units;
    private int $metricCount;
    private int $cmap;
    private int $cmapFormat;
    private array $characters=[];
    private array $pages=[];
    private int $activePage=-1;
    private float $y=0;
    private string $reference;

    public function __construct(string $reference)
    {
        $font=file_get_contents(dirname(__DIR__).'/assets/fonts/NotoSans-Regular.ttf');
        if ($font===false || substr($font,0,4)!=="\0\1\0\0") throw new RuntimeException('The invoice font is unavailable.');
        $this->font=$font;$this->reference=$reference;
        for($i=0,$n=$this->u16(4);$i<$n;$i++) {
            $offset=12+$i*16;$tag=substr($font,$offset,4);
            $start=$this->u32($offset+8);$length=$this->u32($offset+12);
            if($start+$length>strlen($font))throw new RuntimeException('Invalid invoice font.');
            $this->tables[$tag]=$start;
        }
        foreach(['head','hhea','hmtx','maxp','cmap'] as $tag)if(!isset($this->tables[$tag]))throw new RuntimeException('Incomplete invoice font.');
        $this->units=$this->u16($this->tables['head']+18);
        $this->metricCount=$this->u16($this->tables['hhea']+34);
        $start=$this->tables['cmap'];$selected=null;
        for($i=0,$n=$this->u16($start+2);$i<$n;$i++) {
            $record=$start+4+$i*8;$platform=$this->u16($record);$encoding=$this->u16($record+2);
            $map=$start+$this->u32($record+4);$format=$this->u16($map);
            if(($platform===0||($platform===3&&in_array($encoding,[1,10],true)))&&in_array($format,[4,12],true)) {
                if($selected===null||$format===12)$selected=[$map,$format];
            }
        }
        if(!$selected||!$this->units||!$this->metricCount)throw new RuntimeException('Unsupported invoice font.');
        [$this->cmap,$this->cmapFormat]=$selected;
    }

    private function u16(int $offset): int { return unpack('n',substr($this->font,$offset,2))[1]; }
    private function s16(int $offset): int { $v=$this->u16($offset);return $v>32767?$v-65536:$v; }
    private function u32(int $offset): int { return unpack('N',substr($this->font,$offset,4))[1]; }
    private function scale(int $value): int { return (int)round($value*1000/$this->units); }
    private function glyph(int $point): int
    {
        $map=$this->cmap;
        if($this->cmapFormat===12) {
            $low=0;$high=$this->u32($map+12)-1;
            while($low<=$high) {
                $mid=(int)(($low+$high)/2);$group=$map+16+$mid*12;
                $start=$this->u32($group);$end=$this->u32($group+4);
                if($point<$start)$high=$mid-1;elseif($point>$end)$low=$mid+1;
                else return $this->u32($group+8)+$point-$start;
            }
            return 0;
        }
        if($point>65535)return 0;
        $segments=(int)($this->u16($map+6)/2);
        for($i=0;$i<$segments;$i++) {
            $end=$this->u16($map+14+$i*2);
            if($point>$end)continue;
            $start=$this->u16($map+16+$segments*2+$i*2);
            if($point<$start)return 0;
            $delta=$this->s16($map+16+$segments*4+$i*2);
            $rangeOffset=$map+16+$segments*6+$i*2;$range=$this->u16($rangeOffset);
            if(!$range)return ($point+$delta)&65535;
            $glyph=$this->u16($rangeOffset+$range+($point-$start)*2);
            return $glyph?($glyph+$delta)&65535:0;
        }
        return 0;
    }
    private function character(string $character): array
    {
        if(isset($this->characters[$character]))return $this->characters[$character];
        $point=mb_ord($character,'UTF-8');$glyph=$this->glyph($point);
        $width=$this->scale($this->u16($this->tables['hmtx']+min($glyph,$this->metricCount-1)*4));
        return $this->characters[$character]=['cid'=>count($this->characters)+1,'glyph'=>$glyph,'width'=>$width,
            'unicode'=>strtoupper(bin2hex(mb_convert_encoding($character,'UTF-16BE','UTF-8')))];
    }
    private function clean(string $text): string
    {
        $text=mb_convert_encoding($text,'UTF-8','UTF-8');
        return preg_replace('/[\x00-\x1F\x7F]/u',' ',$text)??'';
    }
    private function width(string $text,float $size): float
    {
        $width=0;foreach(mb_str_split($text,1,'UTF-8') as $character)$width+=$this->character($character)['width'];
        return $width*$size/1000;
    }
    private function text(string $text,float $x,float $y,float $size=10,array $color=[24,43,68]): void
    {
        $encoded='';foreach(mb_str_split($this->clean($text),1,'UTF-8') as $character)$encoded.=sprintf('%04X',$this->character($character)['cid']);
        $this->pages[$this->activePage].=sprintf("%.3F %.3F %.3F rg BT /F1 %.2F Tf 1 0 0 1 %.2F %.2F Tm <%s> Tj ET\n",
            $color[0]/255,$color[1]/255,$color[2]/255,$size,$x,$y,$encoded);
    }
    private function line(float $y): void
    {
        $this->pages[$this->activePage].=sprintf("0.88 0.91 0.95 RG 0.7 w 42 %.2F m 553 %.2F l S\n",$y,$y);
    }
    private function page(): void
    {
        $this->pages[]='';
        $this->activePage=count($this->pages)-1;
        $this->text('Babies Baby Products Trading',42,799,17);
        $this->text('ORDER INVOICE',42,773,13,[35,126,136]);
        $this->text($this->reference,42,752,10);
        $this->line(739);$this->y=719;
    }
    private function ensure(float $height): void { if($this->y-$height<73)$this->page(); }
    private function wrapped(string $text,float $width,float $size=10): array
    {
        $words=preg_split('/\s+/u',trim($this->clean($text)))?:[];$lines=[];$line='';
        foreach($words as $word) {
            if($word==='')continue;
            $candidate=$line===''?$word:$line.' '.$word;
            if($this->width($candidate,$size)<=$width){$line=$candidate;continue;}
            if($line!==''){$lines[]=$line;$line='';}
            foreach(mb_str_split($word,1,'UTF-8') as $character) {
                if($line!==''&&$this->width($line.$character,$size)>$width){$lines[]=$line;$line='';}
                $line.=$character;
            }
        }
        if($line!==''||!$lines)$lines[]=$line;
        return $lines;
    }
    private function paragraph(string $text,float $size=10,float $gap=4): void
    {
        foreach($this->wrapped($text,511,$size) as $line){$this->ensure(15);$this->text($line,42,$this->y,$size);$this->y-=15;}
        $this->y-=$gap;
    }
    private function itemHeader(): void
    {
        $this->ensure(45);
        $this->text('Product / option',42,$this->y,10,[98,115,138]);
        $this->text('Qty',344,$this->y,10,[98,115,138]);
        $this->text('Unit price',388,$this->y,10,[98,115,138]);
        $this->text('Line total',477,$this->y,10,[98,115,138]);
        $this->y-=11;$this->line($this->y);$this->y-=19;
    }
    public function render(array $order,array $items): string
    {
        $this->page();
        $this->paragraph('Order date: '.(string)$order['created_at']);
        $this->paragraph('Customer: '.(string)$order['customer_name']);
        if(!empty($order['customer_email']))$this->paragraph('Email: '.(string)$order['customer_email']);
        if(!empty($order['phone']))$this->paragraph('Mobile: '.(string)$order['phone']);
        $address=implode(', ',array_filter(array_map(fn($key)=>trim((string)($order[$key]??'')),['address','barangay','city','zip_code'])));
        if($address!=='')$this->paragraph('Delivery address: '.$address);
        $this->paragraph('Fulfillment: '.(string)$order['fulfillment_status']);
        $method=$order['payment_method']==='card'?'Credit/Debit Card':strtoupper((string)$order['payment_method']);
        $status=!empty($order['_invoice_local_simulation'])?'Payment Approved':str_replace('_',' ',(string)$order['payment_status']);
        $this->paragraph('Payment: '.$method.' / '.$status);
        if(!empty($order['_invoice_local_simulation']))$this->paragraph('Demo mode - no real charge. This document records a local demonstration.');
        elseif(!empty($order['_invoice_test_payment']))$this->paragraph('TEST MODE: Processor test payment confirmed. No real funds were transferred.');
        $this->y-=7;$this->itemHeader();
        $money=fn($value)=>'₱'.number_format((float)$value,2,'.',',');
        foreach($items as $item) {
            $name=(string)$item['product_name'];
            if(!empty($item['variant_label']))$name.=' · '.(string)$item['variant_label'];
            $lines=$this->wrapped($name,283,10);
            if($this->y-31<73){$this->page();$this->itemHeader();}
            $first=true;
            foreach($lines as $line) {
                if($this->y-21<73){$this->page();$this->itemHeader();}
                $this->text($line,42,$this->y);
                if($first){
                    $this->text(number_format((int)$item['quantity']),344,$this->y);
                    $unit=$money($item['unit_price']);$total=$money($item['line_total']);
                    $this->text($unit,460-$this->width($unit,10),$this->y);
                    $this->text($total,553-$this->width($total,10),$this->y);
                    $first=false;
                }
                $this->y-=15;
            }
            $this->line($this->y+4);$this->y-=14;
        }
        if(!$items)$this->paragraph('No line items are stored for this order.');
        $this->ensure(130);$this->y-=8;
        foreach(['Subtotal'=>'subtotal','Shipping'=>'shipping_fee','Order total'=>'total'] as $label=>$key) {
            $size=$key==='total'?13:11;$this->text($label,344,$this->y,$size);
            $value=$money($order[$key]);$this->text($value,553-$this->width($value,$size),$this->y,$size);
            $this->y-=24;
        }
        $this->y-=8;$this->paragraph('Amounts use the prices and totals saved when this order was placed. Current catalog prices may differ.',9);
        $this->paragraph('Payment status is shown as recorded. An invoice download does not confirm receipt of payment.',9);
        $this->paragraph('This order invoice is a purchase summary, not an official tax invoice.',9);
        $pageCount=count($this->pages);
        foreach($this->pages as $index=>$_) {
            $this->activePage=$index;
            $this->text('Page '.($index+1).' of '.$pageCount,42,38,9,[98,115,138]);
        }
        return $this->bytes();
    }
    private function stream(string $data,string $extra=''): string
    {
        $compressed=gzcompress($data);
        if($compressed===false)throw new RuntimeException('Unable to compress invoice.');
        return '<< /Length '.strlen($compressed).' /Filter /FlateDecode '.$extra.">>\nstream\n".$compressed."\nendstream";
    }
    private function bytes(): string
    {
        $head=$this->tables['head'];$hhea=$this->tables['hhea'];
        $bbox=implode(' ',array_map(fn($offset)=>$this->scale($this->s16($head+$offset)),[36,38,40,42]));
        $cids="\0\0";$widths=[];$mapping=[];
        foreach($this->characters as $info) {
            $cids.=pack('n',$info['glyph']);$widths[]=$info['width'];
            $mapping[]=sprintf('<%04X> <%s>',$info['cid'],$info['unicode']);
        }
        $unicode="/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n/CMapName /WBDVUnicode def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
        foreach(array_chunk($mapping,100) as $chunk)$unicode.=count($chunk)." beginbfchar\n".implode("\n",$chunk)."\nendbfchar\n";
        $unicode.="endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
        $objects=[
            1=>'<< /Type /Catalog /Pages 2 0 R >>',
            2=>'',
            3=>'<< /Type /Font /Subtype /Type0 /BaseFont /NotoSans-Regular /Encoding /Identity-H /DescendantFonts [4 0 R] /ToUnicode 8 0 R >>',
            4=>'<< /Type /Font /Subtype /CIDFontType2 /BaseFont /NotoSans-Regular /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor 5 0 R /DW 1000 /W [1 ['.implode(' ',$widths).']] /CIDToGIDMap 7 0 R >>',
            5=>'<< /Type /FontDescriptor /FontName /NotoSans-Regular /Flags 32 /FontBBox ['.$bbox.'] /ItalicAngle 0 /Ascent '.$this->scale($this->s16($hhea+4)).' /Descent '.$this->scale($this->s16($hhea+6)).' /CapHeight 714 /StemV 80 /FontFile2 6 0 R >>',
            6=>$this->stream($this->font,'/Length1 '.strlen($this->font).' '),
            7=>$this->stream($cids),8=>$this->stream($unicode),
        ];
        $kids=[];
        foreach($this->pages as $index=>$page) {
            $id=9+$index*2;$content=$id+1;$kids[]=$id.' 0 R';
            $objects[$id]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$content.' 0 R >>';
            $objects[$content]=$this->stream($page);
        }
        $objects[2]='<< /Type /Pages /Count '.count($this->pages).' /Kids ['.implode(' ',$kids).'] >>';
        ksort($objects);$pdf="%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";$offsets=[0];
        foreach($objects as $id=>$object){$offsets[$id]=strlen($pdf);$pdf.=$id." 0 obj\n".$object."\nendobj\n";}
        $xref=strlen($pdf);$pdf.="xref\n0 ".count($offsets)."\n0000000000 65535 f \n";
        for($id=1;$id<count($offsets);$id++)$pdf.=sprintf("%010d 00000 n \n",$offsets[$id]);
        return $pdf.'trailer << /Size '.count($offsets).' /Root 1 0 R >>'."\nstartxref\n".$xref."\n%%EOF\n";
    }
}
