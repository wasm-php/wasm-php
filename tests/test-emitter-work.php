<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/autoload.php';
$emitter=new \Wasm\Compiler\Emitter();
$method=new ReflectionMethod($emitter,'compile_stack_run');
$run=[[0x20,0],[0x21,1],[0x20,2],[0x21,1],[0x20,1]];
$code=$method->invoke($emitter,$run);
if(str_contains($code,'$l[0]')||!str_contains($code,'$l[2]')||!str_contains($code,'$s[]=')){
	throw new RuntimeException('Incorrect local liveness');
}
$run=[];
for($i=0;$i<5000;$i++){
	$run[]=[0x20,$i];
	$run[]=[0x1a,null];
}
$code=$method->invoke($emitter,$run);
if($code!==''){
	throw new RuntimeException('Dead definitions retained');
}
$run=[[0x20,0],[0x41,2],[0x6a,null],[0x41,3],[0x6a,null],[0x1a,null]];
if($method->invoke($emitter,$run)!==''){
	throw new RuntimeException('Transitive dead definitions retained');
}
echo"Emitter liveness tests passed\n";
