<?php
declare(strict_types=1);
$root=$argv[1];
$mode=$argv[2];
require$root.'/autoload.php';
if($mode==='emitter'){
	$e=new Wasm\Compiler\Emitter();
	$m=new ReflectionMethod($e,'compile_stack_run');
	$r=[];
	for($i=0;$i<10000;$i++){
		$r[]=[0x20,$i];
		$r[]=[0x1a,null];
	}
	$t=hrtime(true);
	if($m->invoke($e,$r)!==''){
		throw new RuntimeException('Unexpected code');
	}
	echo json_encode(['ms'=>(hrtime(true)-$t)/1e6]);
	exit;
}
$app=$mode;
$path=$root.'/examples/'.$app.'/'.($app==='QuickJS'?'quickjs.wasm':'sqlite3.wasm');
$d=sys_get_temp_dir().'/wbench-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	$bytes=file_get_contents($path);
	$t=hrtime(true);
	(new Wasm\Compiler())->transpile_bytes($bytes,$d.'/module.php');
	$compile=(hrtime(true)-$t)/1e6;
	$peak=memory_get_peak_usage();
	foreach(glob($root.'/examples/'.$app.'/src/*.php')as$p){
		require_once$p;
	}
	$prefix=$app==='QuickJS'?'QuickJS':'Sqlite';
	$ns=$app.'\\';
	if(!class_exists($ns.$prefix,false)){
		$ns='Wasm\\';
	}
	$adapter=$ns.$prefix.'Emscripten';
	$wrapper=$ns.$prefix;
	$factory=require$d.'/module.php';
	$m=$adapter::instantiate($factory);
	$o=new$wrapper($m);
	if($app==='SQLite'){
		$o->query('CREATE TABLE t(v INTEGER)');
		$o->query('INSERT INTO t VALUES (10),(20),(30)');
	}
	$t=hrtime(true);
	for($i=0;$i<100;$i++){
		if($app==='QuickJS'){
			if($o->eval('6*7')!==42){
				throw new RuntimeException('Wrong result');
			}
		}else{
			if($o->query('SELECT sum(v) FROM t')!==[[60]]){
				throw new RuntimeException('Wrong result');
			}
		}
	}
	$exec=(hrtime(true)-$t)/1e6;
	$o->close();
	echo json_encode(['compile_ms'=>$compile,'peak_bytes'=>$peak,'execution_ms'=>$exec]);
}finally{
	foreach(glob($d.'/*')as$p){
		unlink($p);
	}rmdir($d);
}
