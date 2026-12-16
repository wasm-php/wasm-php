<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\{Runtime,ExecutionBudget,ResourceLimitException};
$dir=sys_get_temp_dir().'/wasm-calls-'.bin2hex(random_bytes(8));
mkdir($dir);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$body=fn($s)=>chr(strlen($s)+2)."\0".$s."\x0b";
$h="\0asm\1\0\0\0";
function limit(callable$f,string$message):void{
	try{
		$f();
	}catch(ResourceLimitException$e){
		if($e->getMessage()!==$message){
			throw$e;
		}
		return;
	}
	throw new Exception('Expected '.$message);
}
try{
	foreach([0x10,0x12]as$op){
		$wasm=$h.$sec(1,"\1\x60\1\x7f\1\x7f").$sec(3,"\1\0").$sec(7,"\1\3run\0\0").$sec(10,"\1".$body("\x20\0\x45\x04\x7f\x41\x07\x05\x20\0\x41\1\x6b".chr($op)."\0\x0b"));
		$path="$dir/rec-$op.wasm";
		file_put_contents($path,$wasm);
		foreach([null,"$dir/cache"]as$cache){
			$m=(new Runtime($cache))->load($path);
			if($m->invoke('run',[0])!==7){
				throw new Exception('Base case');
			}
			if($op===0x10){
				limit(fn()=>$m->invoke('run',[20],budget:new ExecutionBudget(max_call_depth:4)),'Call limit');
			}elseif($m->invoke('run',[1000],budget:new ExecutionBudget(max_call_depth:4))!==7){
				throw new Exception('Tail recursion');
			}
		}
	}
	$wasm=$h.$sec(1,"\1\x60\0\1\x7f").$sec(2,"\1\1m\1f\0\0").$sec(3,"\1\0").$sec(7,"\1\3run\0\1").$sec(10,"\1".$body("\x10\0\x1a\x10\0"));
	$path="$dir/host.wasm";
	file_put_contents($path,$wasm);
	foreach([null,"$dir/cache"]as$cache){
		$calls=0;
		$m=(new Runtime($cache))->load($path,['m'=>['f'=>function()use(&$calls){
			++$calls;
			return 7;
		}]]);
		$b=new ExecutionBudget(max_host_calls:1);
		limit(fn()=>$m->invoke('run',budget:$b),'Host call limit');
		if($calls!==1||$b->host_calls()!==1){
			throw new Exception('Host count');
		}
		$b=new ExecutionBudget(max_host_calls:2);
		if($m->invoke('run',budget:$b)!==7||$b->host_calls()!==2){
			throw new Exception('Host success');
		}
	}
	foreach([null,"$dir/cache"]as$cache){
		$b=new ExecutionBudget();
		$calls=0;
		$m=(new Runtime($cache))->load($path,['m'=>['f'=>function()use($b,&$calls){
			++$calls;
			$b->cancel();
			return 7;
		}]]);
		limit(fn()=>$m->invoke('run',budget:$b),'Execution cancelled');
		if($calls!==1){
			throw new Exception('Cancellation callback count');
		}
	}
	$provider=$h.$sec(1,"\1\x60\0\1\x7f").$sec(3,"\1\0").$sec(7,"\1\1f\0\0").$sec(10,"\1".$body("\x41\7"));
	file_put_contents("$dir/provider.wasm",$provider);
	foreach([null,"$dir/cache"]as$a){
		foreach([null,"$dir/cache"]as$c){
			$p=(new Runtime($a))->load("$dir/provider.wasm");
			$m=(new Runtime($c))->load($path,['m'=>$p->link_exports()]);
			$b=new ExecutionBudget(max_host_calls:0);
			if($m->invoke('run',budget:$b)!==7||$b->host_calls()!==0){
				throw new Exception('Linked call counted as host');
			}
			limit(fn()=>$m->invoke('run',budget:new ExecutionBudget(max_call_depth:2)),'Call limit');
		}
	}
	echo"Call depth, tail recursion and host limits passed on both backends\n";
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
