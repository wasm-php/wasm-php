<?php
$root=$argv[1]??dirname(__DIR__);
require$root.'/vendor/autoload.php';
$dir=sys_get_temp_dir().'/wasm-cache-bench-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$path=$root.'/vendor/wasm-php/quickjs/quickjs.wasm';
$r=new Wasm\Runtime($dir);
try{
	require_once$root."/src/Runtime/runtime.php";
	$samples=[];
	for($i=0;$i<4;$i++){
		$t=hrtime(true);
		$q=QuickJS\QuickJS::create(factory:fn($imports)=>$r->load($path,$imports));
		$load=(hrtime(true)-$t)/1e6;
		$t=hrtime(true);
		if($q->eval('6*7')!==42){
			throw new Exception('QuickJS failed');
		}
		$exec=(hrtime(true)-$t)/1e6;
		$q->close();
		unset($q);
		gc_collect_cycles();
		$samples[]=['load_init_ms'=>$load,'eval_ms'=>$exec];
	}
	echo json_encode(['root'=>$root,'samples'=>$samples,'peak_bytes'=>memory_get_peak_usage()],JSON_PRETTY_PRINT),"\n";
}finally{
	foreach(glob($dir.'/*')as$p){
		unlink($p);
	}rmdir($dir);
}
