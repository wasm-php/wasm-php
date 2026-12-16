<?php
$root=$argv[1]??dirname(__DIR__);
require$root.'/autoload.php';
foreach(glob($root.'/examples/QuickJS/src/*.php')as$p){
	require_once$p;
}
$adapter=class_exists(QuickJS\QuickJSEmscripten::class,false)?QuickJS\QuickJSEmscripten::class:Wasm\QuickJSEmscripten::class;
$wrapper=class_exists(QuickJS\QuickJS::class,false)?QuickJS\QuickJS::class:Wasm\QuickJS::class;
$dir=sys_get_temp_dir().'/wasm-cache-bench-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$path=$root.'/examples/QuickJS/quickjs.wasm';
$r=new Wasm\Runtime($dir);
try{
	require_once$root."/src/Runtime/runtime.php";
	$samples=[];
	for($i=0;$i<4;$i++){
		$t=hrtime(true);
		$m=$adapter::instantiate(fn($imports)=>$r->load($path,$imports));
		$load=(hrtime(true)-$t)/1e6;
		$q=new$wrapper($m);
		$t=hrtime(true);
		if($q->eval('6*7')!==42){
			throw new Exception('QuickJS failed');
		}
		$exec=(hrtime(true)-$t)/1e6;
		$q->close();
		unset($q,$m);
		gc_collect_cycles();
		$samples[]=['load_init_ms'=>$load,'eval_ms'=>$exec];
	}
	echo json_encode(['root'=>$root,'samples'=>$samples,'peak_bytes'=>memory_get_peak_usage()],JSON_PRETTY_PRINT),"\n";
}finally{
	foreach(glob($dir.'/*')as$p){
		unlink($p);
	}rmdir($dir);
}
