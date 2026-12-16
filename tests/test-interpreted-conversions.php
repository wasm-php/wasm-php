<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Runtime;
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$d=sys_get_temp_dir().'/wasm-conversions-'.bin2hex(random_bytes(8));
mkdir($d,0700);
$count=0;
try{
	$cases=[
		[0x7e,0x7f,"\xa7",4294967297,1],
		[0x7f,0x7e,"\xac",-1,-1],
		[0x7f,0x7e,"\xad",-1,4294967295],
		[0x7c,0x7f,"\xaa",-3.9,-3],
		[0x7c,0x7f,"\xab",4294967295.0,-1],
		[0x7d,0x7e,"\xae",-3.5,-3],
		[0x7c,0x7e,"\xb0",-9223372036854775808.0,PHP_INT_MIN],
		[0x7f,0x7d,"\xb2",16777217,16777216.0],
		[0x7f,0x7c,"\xb8",-1,4294967295.0],
		[0x7c,0x7d,"\xb6",16777217.0,16777216.0],
		[0x7d,0x7c,"\xbb",-0.0,-0.0],
		[0x7d,0x7f,"\xbc",-0.0,-2147483648],
		[0x7c,0x7e,"\xbd",-0.0,PHP_INT_MIN],
		[0x7f,0x7d,"\xbe",-2147483648,-0.0],
		[0x7e,0x7c,"\xbf",PHP_INT_MIN,-0.0],
		[0x7d,0x7f,"\xfc\x00",NAN,0],
		[0x7d,0x7f,"\xfc\x01",INF,-1],
		[0x7c,0x7f,"\xfc\x02",-INF,-2147483648],
		[0x7c,0x7f,"\xfc\x03",-1.0,0],
		[0x7d,0x7e,"\xfc\x04",INF,PHP_INT_MAX],
		[0x7d,0x7e,"\xfc\x05",-INF,0],
		[0x7c,0x7e,"\xfc\x06",-INF,PHP_INT_MIN],
		[0x7c,0x7e,"\xfc\x07",INF,-1],
	];
	foreach($cases as$k=>[$p,$r,$op,$arg,$expected]){
		$body="\0\x20\0".$op."\x0b";
		$wasm="\0asm\1\0\0\0".$sec(1,"\1\x60\1".chr($p)."\1".chr($r)).$sec(3,"\1\0").$sec(7,"\1\3run\0\0").$sec(10,"\1".chr(strlen($body)).$body);
		$path="$d/$k.wasm";
		file_put_contents($path,$wasm);
		foreach([null,"$d/cache"]as$cache){
			$v=(new Runtime($cache))->load($path)->invoke('run',[$arg]);
			if(is_float($expected)?pack('e',$v)!==pack('e',$expected):$v!==$expected){
				throw new RuntimeException('Unexpected result for opcode '.bin2hex($op).': '.var_export($v,true));
			}++$count;
		}
	}
	echo"$count conversion assertions passed\n";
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
