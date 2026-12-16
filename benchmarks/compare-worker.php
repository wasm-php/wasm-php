<?php
declare(strict_types=1);
$root=$argv[1];
$mode=$argv[2];
require$root.'/vendor/autoload.php';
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
$path=$app==='QuickJS'
	?$root.'/vendor/wasm-php/quickjs/quickjs.wasm'
	:$root.'/vendor/wasm-php/sqlite/sqlite3.wasm';
$d=sys_get_temp_dir().'/wbench-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	$bytes=file_get_contents($path);
	$t=hrtime(true);
	(new Wasm\Compiler())->transpile_bytes($bytes,$d.'/module.php');
	$compile=(hrtime(true)-$t)/1e6;
	$peak=memory_get_peak_usage();
	$factory=require$d.'/module.php';
	if($app==='QuickJS'){
		$o=QuickJS\QuickJS::create(factory:$factory);
	}else{
		$engine=SQLite\Sqlite::create(factory:$factory);
		$o=$engine->open();
		$o->exec('CREATE TABLE t(v INTEGER)');
		$o->exec('INSERT INTO t VALUES (10),(20),(30)');
	}
	$t=hrtime(true);
	for($i=0;$i<100;$i++){
		if($app==='QuickJS'){
			if($o->eval('6*7')!==42){
				throw new RuntimeException('Wrong result');
			}
		}else{
			if($o->query('SELECT sum(v) AS total FROM t')!==[['total'=>60]]){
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
