<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\{Runtime,TrapException};
$dir=sys_get_temp_dir().'/wasm-diagnostics-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$body=fn($s)=>chr(strlen($s)+2)."\0".$s."\x0b";
$h="\0asm\1\0\0\0";
function diagnostic(callable$f):array{
	try{
		$f();
	}catch(TrapException$e){
		return[get_class($e),$e->getMessage(),$e->wasm_instruction(),$e->wasm_binary_offset(),$e->wasm_stack_trace()];
	}
	throw new RuntimeException('Expected trap');
}
try{
	$cases=['unreachable'=>["\0",0],'divide'=>["\x41\1\x41\0\x6d\x1a",0x6d],'memory'=>["\x41\x7f\x28\2\0\x1a",0x28],'table'=>["\x41\1\x25\0\x1a",0x25],'indirect'=>["\x41\0\x11\0\0",0x11],'null'=>["\xd0\x70\xd4\x1a",0xd4],'nested'=>["\x02\x40\0\x0b",0]];
	foreach($cases as$name=>[$code,$opcode]){
		$wasm=$h.$sec(1,"\1\x60\0\0").$sec(3,"\2\0\0").$sec(4,"\1\x70\0\1").$sec(5,"\1\0\1").$sec(7,"\1\3run\0\1").$sec(10,"\2".$body($code).$body("\x10\0"));
		$path="$dir/$name.wasm";
		file_put_contents($path,$wasm);
		$a=(new Runtime("$dir/cache"))->load($path);
		$i=(new Runtime())->load($path);
		$x=diagnostic(fn()=>$a->invoke('run'));
		$y=diagnostic(fn()=>$i->invoke('run'));
		if($x!==$y||$y[2]['opcode']!==$opcode||$y[3]===null||ord($wasm[$y[3]])!==$opcode||array_column($y[4],'function')!==[0,1]){
			throw new RuntimeException("$name: ".json_encode([$x,$y]));
		}
	}
	$provider=$h.$sec(1,"\1\x60\0\0").$sec(3,"\1\0").$sec(7,"\1\1f\0\0").$sec(10,"\1".$body("\0"));
	$consumer=$h.$sec(1,"\1\x60\0\0").$sec(2,"\1\1m\1f\0\0").$sec(3,"\1\0").$sec(7,"\1\3run\0\1").$sec(10,"\1".$body("\x10\0"));
	file_put_contents("$dir/provider.wasm",$provider);
	file_put_contents("$dir/consumer.wasm",$consumer);
	$baseline=null;
	foreach([null,"$dir/cache"]as$a){
		foreach([null,"$dir/cache"]as$b){
			$p=(new Runtime($a))->load("$dir/provider.wasm");
			$c=(new Runtime($b))->load("$dir/consumer.wasm",['m'=>$p->link_exports()]);
			$d=diagnostic(fn()=>$c->invoke('run'));
			$baseline??=$d;
			if($d!==$baseline||$d[2]['opcode']!==0||ord($provider[$d[3]])!==0){
				throw new RuntimeException('Cross-backend diagnostic mismatch: '.json_encode([$baseline,$d]));
			}
		}
	}
	echo"4 cross-backend diagnostic combinations passed\n";
	echo count($cases)." trap diagnostic parity cases passed\n";
}finally{
	foreach(glob("$dir/cache/*")?:[]as$p){
		unlink($p);
	}
	if(is_dir("$dir/cache")){
		rmdir("$dir/cache");
	}
	foreach(glob("$dir/*")as$p){
		unlink($p);
	}rmdir($dir);
}
