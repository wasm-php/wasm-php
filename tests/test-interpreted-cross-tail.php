<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\{Runtime,Table,ExecutionBudget};
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$body=fn($s)=>chr(strlen($s)+2)."\0".$s."\x0b";
$d=sys_get_temp_dir().'/wasm-cross-tail-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	foreach([0x13,0x15]as$op){
		foreach([0,1]as$i){
			$code="\x20\0\x45\x04\x7f\x41\7\x05\x20\0\x41\1\x6b\x41".chr(1-$i).($op===0x13?"\x13\0\0":"\x25\0\xfb\x16\0\x15\0")."\x0b";
			$wasm="\0asm\1\0\0\0".$sec(1,"\1\x60\1\x7f\1\x7f").$sec(2,"\1\1m\1t\1\x70\1\2\2").$sec(3,"\1\0").$sec(7,"\1\3run\0\0").$sec(9,"\1\0\x41".chr($i)."\x0b\1\0").$sec(10,"\1".$body($code));
			file_put_contents("$d/$op-$i.wasm",$wasm);
		}
		foreach([null,"$d/cache"]as$a){
			foreach([null,"$d/cache"]as$b){
				$t=new Table(2,2);
				$m=(new Runtime($a))->load("$d/$op-0.wasm",['m'=>['t'=>$t]]);
				$n=(new Runtime($b))->load("$d/$op-1.wasm",['m'=>['t'=>$t]]);
				if($m->invoke('run',[100000],budget:new ExecutionBudget(max_call_depth:2,max_host_calls:0,fuel:10000000))!==7){
					throw new RuntimeException('Cross tail result');
				}
				echo"opcode $op ".($a===null?'I':'A').($b===null?'I':'A')." passed\n";
			}
		}
	}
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
