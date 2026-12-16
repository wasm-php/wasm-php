<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\{Runtime,RuntimeConfig,ExecutionBudget,ResourceLimitException};
$dir=sys_get_temp_dir().'/wasm-budget-'.bin2hex(random_bytes(8));
mkdir($dir);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$make=fn($body)=>"\0asm\1\0\0\0".$sec(1,"\1\x60\0\1\x7f").$sec(3,"\1\0").$sec(7,"\1\3run\0\0").$sec(10,"\1".chr(strlen($body)+1)."\0".$body);
function outcome(callable$f):array{
	try{
		return['ok',$f()];
	}catch(ResourceLimitException$e){
		return['limit',$e->getMessage()];
	}
}
try{
	foreach(['scalar'=>"\x41\x07\x0b",'block'=>"\x02\x7f\x41\x07\x0b\x0b",'loop'=>"\x03\x40\x0c\0\x0b\x41\x07\x0b",'try'=>"\x1f\x7f\0\x41\x07\x0b\x0b"]as$name=>$body){
		$path="$dir/$name.wasm";
		file_put_contents($path,$make($body));
		$a=(new Runtime("$dir/cache"))->load($path);
		$i=(new Runtime())->load($path);
		foreach(range(0,12)as$fuel){
			$x=outcome(fn()=>$a->invoke('run',fuel:$fuel));
			$y=outcome(fn()=>$i->invoke('run',fuel:$fuel));
			if($x!==$y){
				throw new Exception("$name fuel $fuel: ".json_encode([$x,$y]));
			}
		}
		foreach([$a,$i]as$m){
			$b=new ExecutionBudget();
			$b->cancel();
			if(outcome(fn()=>$m->invoke('run',budget:$b))[0]!=='limit'){
				throw new Exception('Cancellation');
			}
			if(outcome(fn()=>$m->invoke('run',budget:new ExecutionBudget(timeout_ms:0)))[0]!=='limit'){
				throw new Exception('Deadline');
			}
		}
	}
	echo"52 fuel parity comparisons and 16 cancellation/deadline checks passed\n";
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
