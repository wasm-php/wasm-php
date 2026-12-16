<?php
require __DIR__.'/spec/run.php';
require_once dirname(__DIR__)."/src/Runtime/runtime.php";
$refs=[];
$n=0;
$a=value(['type'=>'anyref','value'=>'7'],$refs);
$b=value(['type'=>'externref','value'=>'7'],$refs);
foreach([[$a,true],[new Wasm\ExternalAnyRef($b),true],[new Wasm\ExternalAnyRef(new stdClass()),false],[$b,false],[null,false],[7,false]]as[$actual,$want]){
	if(matches(['type'=>'anyref','value'=>'7'],$actual,$refs)!==$want){
		throw new RuntimeException('Host identity mismatch');
	}
	$n++;
}
foreach([[$b,true],[$a,false],[null,false],[7,false]]as[$actual,$want]){
	if(matches(['type'=>'externref'],$actual,$refs)!==$want){
		throw new RuntimeException('External pattern mismatch');
	}
	$n++;
}
echo"$n external reference checks passed\n";
