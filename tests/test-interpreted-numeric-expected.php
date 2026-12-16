<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Runtime;
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$d=sys_get_temp_dir().'/wasm-expected-'.bin2hex(random_bytes(8));
mkdir($d,0700);
$count=0;
try{
	$cases=[
		[0x7e,0x7e,0x7c,[PHP_INT_MAX,1],PHP_INT_MIN],
		[0x7e,0x7e,0x7d,[PHP_INT_MIN,1],PHP_INT_MAX],
		[0x7e,0x7e,0x7e,[PHP_INT_MAX,2],-2],
		[0x7e,0x7e,0x80,[-1,2],PHP_INT_MAX],
		[0x7e,0x7e,0x88,[-1,1],PHP_INT_MAX],
		[0x7d,0x7d,0x92,[16777216.0,1.0],16777216.0],
		[0x7d,0x7d,0x96,[0.0,-0.0],-0.0],
		[0x7d,0x7d,0x97,[-0.0,0.0],0.0],
	];
	foreach($cases as$k=>[$p,$r,$op,$args,$expected]){
		$body="\0\x20\0\x20\1".chr($op)."\x0b";
		$wasm="\0asm\1\0\0\0".$sec(1,"\1\x60\2".chr($p).chr($p)."\1".chr($r)).$sec(3,"\1\0").$sec(7,"\1\3run\0\0").$sec(10,"\1".chr(strlen($body)).$body);
		$path="$d/$k.wasm";
		file_put_contents($path,$wasm);
		foreach([null,"$d/cache"]as$cache){
			$v=(new Runtime($cache))->load($path)->invoke('run',$args);
			if(is_float($expected)?pack('e',$v)!==pack('e',$expected):$v!==$expected){
				throw new RuntimeException('Unexpected result for opcode '.dechex($op).': '.var_export($v,true));
			}++$count;
		}
	}
	echo"$count independent expected-result assertions passed\n";
}finally{
	foreach(glob("$d/cache/*")?:[]as$p){
		unlink($p);
	}
	if(is_dir("$d/cache")){
		rmdir("$d/cache");
	}
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
