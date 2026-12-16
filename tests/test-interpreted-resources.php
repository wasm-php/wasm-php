<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\{Runtime,RuntimeConfig,Memory,Table,Exception};
$dir=sys_get_temp_dir().'/wasm-resource-parity-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$h="\0asm\1\0\0\0";
function rejected(callable$f):void{
	try{
		$f();
	}catch(Exception$e){
		return;
	}
	throw new Exception('Expected resource rejection');
}
try{
	$mi="\1p\1m\2\1\1\4";
	$ti="\1p\1t\1\x70\1\1\4";
	$alias=$h.$sec(2,"\4".$mi.$mi.$ti.$ti);
	$distinct=$h.$sec(2,"\4".$mi."\1p\1n\2\1\1\4".$ti."\1p\1u\1\x70\1\1\4");
	file_put_contents("$dir/alias.wasm",$alias);
	file_put_contents("$dir/distinct.wasm",$distinct);
	foreach([null,"$dir/cache"]as$cache){
		$r=new Runtime($cache,new RuntimeConfig(max_memory_pages:3,max_table_elements:3));
		$a=new Memory(1,4);
		$b=new Memory(1,4);
		$t=new Table(1,4);
		$u=new Table(1,4);
		$imports=['p'=>['m'=>$a,'n'=>$b,'t'=>$t,'u'=>$u]];
		$m=$r->load("$dir/alias.wasm",$imports);
		if($m->memory(0)!==$m->memory(1)||$a->grow(2)!==1||$t->grow(2)!==1){
			throw new Exception('Alias charged twice');
		}
		if($a->grow(1)!==-1||$t->grow(1)!==-1){
			throw new Exception('Alias growth limit');
		}
		unset($m);
		gc_collect_cycles();
		if($a->grow(1)!==3||$t->grow(1)!==3){
			throw new Exception('Alias budget not released');
		}
		$a=new Memory(1,4);
		$t=new Table(1,4);
		$imports['p']['m']=$a;
		$imports['p']['t']=$t;
		$m=$r->load("$dir/distinct.wasm",$imports);
		if($a->grow(1)!==1||$b->grow(1)!==-1||$t->grow(1)!==1||$u->grow(1)!==-1){
			throw new Exception('Distinct growth accounting');
		}
		unset($m);
		gc_collect_cycles();
		if($b->grow(1)!==1||$u->grow(1)!==1){
			throw new Exception('Distinct budget not released');
		}
		rejected(fn()=>(new Runtime($cache,new RuntimeConfig(max_memory_pages:1,max_table_elements:1)))->load("$dir/distinct.wasm",$imports));
	}
	echo"Imported memory/table alias, growth and release parity passed\n";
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
