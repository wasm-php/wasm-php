<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
use Wasm\Exception;
$d=sys_get_temp_dir().'/wasm-exn-table-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	$h="\0asm\1\0\0\0";
	$b=$h."\x04\x04\x01\x74\x00\x02\x07\x05\x01\x01t\x01\x00";
	(new Compiler())->transpile_bytes($b,"$d/table.php");
	$m=(require"$d/table.php")([]);
	$t=$m->link_exports()['t'];
	if($t->type!==0x74||$t->get_array_copy()!==[null,null]){
		throw new RuntimeException('Invalid exception table');
	}
	foreach(["\x04\x04\x01\x7f\x00\x02","\x04\x05\x01\x64\x74\x00\x02"]as$bad){
		try{
			(new Compiler())->transpile_bytes($h.$bad,"$d/bad.php");
		}catch(Exception$e){
			continue;
		}
		throw new RuntimeException('Invalid table accepted');
	}
	echo"Null exception table regression passed\n";
}finally{
	foreach(glob("$d/*")as$f){
		unlink($f);
	}rmdir($d);
}
