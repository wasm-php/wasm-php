<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
use Wasm\Runtime;
use Wasm\RuntimeConfig;
$dir=sys_get_temp_dir().'/wasm-limits-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$wasm="\0asm\1\0\0\0".$sec(1,"\1\x60\0\1\x7f").$sec(3,"\1\0").$sec(4,"\1\x70\1\2\4").$sec(5,"\1\1\1\4").$sec(7,"\1\3run\0\0").$sec(10,"\1\4\0\x41\7\x0b");
function expect_failure(callable$fn,string$type):void{
	try{
		$fn();
	}catch(Throwable$e){
		if($e instanceof$type){
			return;
		}
		throw$e;
	}
	throw new Exception('Expected '.$type);
}
try{
	file_put_contents("$dir/in.wasm",$wasm);{
		$out="$dir/module.php";
		(new Compiler())->transpile_bytes($wasm,$out);
		$factory=require$out;
		$config=new RuntimeConfig(max_memory_pages:2,max_table_elements:2,fuel:10);
		$module=$factory(runtime_config:$config);
		if($module->invoke('run')!==7||$module->memory()->grow(1)!==1||$module->memory()->grow(1)!==-1){
			throw new Exception('Memory limit');
		}
		expect_failure(fn()=>$factory(runtime_config:new RuntimeConfig(max_memory_pages:0)),\Wasm\Exception::class);
		expect_failure(fn()=>$factory(runtime_config:new RuntimeConfig(max_table_elements:1)),\Wasm\Exception::class);
		expect_failure(fn()=>$factory(runtime_config:new RuntimeConfig(fuel:0))->invoke('run',fuel:100),\Wasm\ResourceLimitException::class);
		$runtime=new Runtime("$dir/cache",$config);
		if($runtime->load("$dir/in.wasm")->invoke('run')!==7){
			throw new Exception('Runtime config');
		}
		expect_failure(fn()=>(new Runtime("$dir/cache",new RuntimeConfig(fuel:0)))->load("$dir/in.wasm")->invoke('run'),\Wasm\ResourceLimitException::class);
	}
	$huge="\0asm\1\0\0\0".$sec(4,"\1\x70\4".str_repeat("\xff",9)."\1");
	(new Compiler())->transpile_bytes($huge,"$dir/huge.php");
	$hugeFactory=require"$dir/huge.php";
	expect_failure(fn()=>$hugeFactory(),\Wasm\ResourceLimitException::class);
	$provider="\0asm\1\0\0\0".$sec(5,"\1\1\1\4").$sec(7,"\1\1m\2\0");
	(new Compiler())->transpile_bytes($provider,"$dir/provider.php");
	$providerFactory=require"$dir/provider.php";
	$providerModule=$providerFactory(runtime_config:new RuntimeConfig(max_memory_pages:2));
	$import="\1p\1m\2\1\1\4";
	$consumer="\0asm\1\0\0\0".$sec(2,"\2".$import.$import);
	(new Compiler())->transpile_bytes($consumer,"$dir/consumer.php");
	$consumerFactory=require"$dir/consumer.php";
	$consumerModule=$consumerFactory(['p'=>$providerModule->link_exports()],runtime_config:new RuntimeConfig(max_memory_pages:2));
	if($consumerModule->memory(0)!==$consumerModule->memory(1)){
		throw new Exception('Memory alias mismatch');
	}
	$a=new \Wasm\Memory(1,4);
	$b=new \Wasm\Memory(1,4);
	$budget=new \Wasm\MemoryBudget(3);
	$a->attach_budget($budget);
	$a->attach_budget($budget);
	$b->attach_budget($budget);
	if($a->grow(1)!==1||$b->grow(1)!==-1||$budget->stats()['usedPages']!==3){
		throw new Exception('Imported growth accounting');
	}
	$a->detach_budget($budget);
	if($b->grow(1)!==1||$budget->stats()['usedPages']!==2){
		throw new Exception('Imported budget release');
	}
	$ta=new \Wasm\Table(1,4);
	$tb=new \Wasm\Table(1,4);
	$tbudget=new \Wasm\TableBudget(3);
	$ta->attach_budget($tbudget);
	$ta->attach_budget($tbudget);
	$tb->attach_budget($tbudget);
	if($ta->grow(1)!==1||$tb->grow(1)!==-1||$tbudget->stats()['usedElements']!==3){
		throw new Exception('Imported table growth accounting');
	}
	$ta->detach_budget($tbudget);
	if($tb->grow(1)!==1||$tbudget->stats()['usedElements']!==2){
		throw new Exception('Imported table budget release');
	}
	$bad="\0asm\1\0\0\0".$sec(2,"\1\1p\1m\2\1\1\2");
	(new Compiler())->transpile_bytes($bad,"$dir/bad.php");
	$badFactory=require"$dir/bad.php";
	expect_failure(fn()=>$badFactory(['p'=>$providerModule->link_exports()],runtime_config:new RuntimeConfig(max_memory_pages:2)),\Wasm\LinkingException::class);
	expect_failure(fn()=>new RuntimeConfig(max_call_depth:0),InvalidArgumentException::class);
	echo"Resource limits passed in compiler and cache paths\n";
}finally{
	foreach(glob("$dir/cache/*")as$p){
		unlink($p);
	}
	if(is_dir("$dir/cache")){
		rmdir("$dir/cache");
	}
	foreach(glob("$dir/*")as$p){
		unlink($p);
	}rmdir($dir);
}
