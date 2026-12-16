<?php
require __DIR__.'/spec/run.php';
require_once dirname(__DIR__).'/src/Runtime/runtime.php';
$refs=[];
$values=[new Wasm\ArrayRef([]),new Wasm\StructRef([]),new Wasm\I31Ref(7),new Wasm\ExternalAnyRef(new stdClass()),null,-1,7,new stdClass()];
foreach(['arrayref'=>[0],'structref'=>[1],'i31ref'=>[2],'eqref'=>[0,1,2]]as$type=>$allowed){
	foreach($values as$i=>$actual){
		if(matches(['type'=>$type],$actual,$refs)!==in_array($i,$allowed,true)){
			throw new RuntimeException('Incorrect GC result match: '.$type.' / '.$i);
		}
	}
}
echo"32 GC reference result checks passed\n";
