<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\{Runtime,Exception};
function diff_leb(int$n):string{
	$s='';
	do{
		$b=$n&127;
		$n>>=7;
		$s.=chr($b|($n?128:0));
	}while($n);
	return$s;
}
function diff_sec(int$id,string$s):string{
	return chr($id).diff_leb(strlen($s)).$s;
}
function diff_outcome(callable$f):array{
	try{
		$v=$f();
		return['ok',is_float($v)?(is_nan($v)?'nan':bin2hex(pack('e',$v))):$v];
	}catch(Exception$e){
		return[get_class($e),$e->getMessage()];
	}
}
$d=sys_get_temp_dir().'/wasm-diff-'.bin2hex(random_bytes(8));
mkdir($d,0700);
$count=0;
try{
	$cases=[];
	$ints=[-2147483648,-65536,-1,0,1,65536,2147483647];
	foreach([0x6a,0x6b,0x6c,0x6d,0x6e,0x6f,0x70,0x71,0x72,0x73,0x74,0x75,0x76,0x77,0x78]as$op){
		$cases[]=[0x7f,0x7f,"\x20\0\x20\1".chr($op),$ints];
	}
	$floats=[-INF,-1.0,-0.0,0.0,1.0,INF,NAN,1e-300,1e300];
	foreach([0xa0,0xa1,0xa2,0xa3,0xa4,0xa5,0xa6]as$op){
		$cases[]=[0x7c,0x7c,"\x20\0\x20\1".chr($op),$floats];
	}
	$wide=[PHP_INT_MIN,PHP_INT_MAX,-4294967296,-1,0,1,4294967296];
	foreach(range(0x7c,0x8a)as$op){
		$cases[]=[0x7e,0x7e,"\x20\0\x20\1".chr($op),$wide];
	}
	$single=[-INF,-1.0,-0.0,0.0,1.0,INF,NAN,1e-40,1e38];
	foreach(range(0x92,0x98)as$op){
		$cases[]=[0x7d,0x7d,"\x20\0\x20\1".chr($op),$single];
	}
	foreach($cases as$k=>[$param,$result,$code,$values]){
		$body="\0".$code."\x0b";
		$wasm="\0asm\1\0\0\0".diff_sec(1,"\1\x60\2".chr($param).chr($param)."\1".chr($result)).diff_sec(3,"\1\0").diff_sec(7,"\1\3run\0\0").diff_sec(10,"\1".diff_leb(strlen($body)).$body);
		$path="$d/$k.wasm";
		file_put_contents($path,$wasm);
		$i=(new Runtime())->load($path);
		$a=(new Runtime("$d/cache"))->load($path);
		foreach($values as$x){
			foreach($values as$y){
				foreach([0,1,2,3,4,100]as$fuel){
					$left=diff_outcome(fn()=>$i->invoke('run',[$x,$y],fuel:$fuel));
					$right=diff_outcome(fn()=>$a->invoke('run',[$x,$y],fuel:$fuel));
					if($left!==$right){
						throw new RuntimeException("Mismatch opcode ".bin2hex(substr($code,-1))." fuel $fuel args ".var_export([$x,$y],true).": ".var_export([$left,$right],true));
					}
					++$count;
				}
			}
		}
	}
	echo"$count differential comparisons passed\n";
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
