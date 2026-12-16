<?php
require __DIR__.'/spec/run.php';
$refs=[];
foreach([0,1,-2,-1,null,new stdClass(),'0']as$actual){
	if(matches(['type'=>'funcref'],$actual,$refs)!==(is_int($actual)&&$actual!==-1)){
		throw new RuntimeException('Function reference pattern mismatch');
	}
}
echo"7 function reference pattern checks passed\n";
