<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler\Frontend;
$types="\3\x60\0\0\x4e\2\x4f\0\x60\1\x63\2\0\x60\1\x63\1\0\x60\0\0";
$f=new Frontend("\0asm\1\0\0\0\1".chr(strlen($types)).$types);
$expected=[];
foreach([[0,1],[1,3],[1,3],[3,4]]as[$start,$end]){
	$expected[]=['final'=>true,'supertype'=>null,'group_start'=>$start,'group_end'=>$end];
}
if($f->type_metadata()!==$expected){
	throw new RuntimeException('Incorrect type metadata');
}
$types="\1\x50\0\x60\0\0";
$f=new Frontend("\0asm\1\0\0\0\1".chr(strlen($types)).$types);
if($f->type_metadata()!==[['final'=>false,'supertype'=>null,'group_start'=>0,'group_end'=>1]]){
	throw new RuntimeException('Incorrect non-final metadata');
}
echo"Type metadata: passed\n";
