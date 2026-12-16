<?php
require __DIR__.'/spec/run.php';
$refs=[];
$n=0;
foreach(['refnull','nullfuncref','nullref','nullexnref','nullexternref','anyref','exnref']as$t){
	$e=['type'=>$t];
	if(in_array($t,['anyref','exnref'],true)){
		$e['value']='null';
	}
	foreach([null,-1,0,1,new stdClass()]as$a){
		$want=($a===null&&$t!=='nullfuncref')||($a===-1&&in_array($t,['refnull','nullfuncref'],true));
		if(matches($e,$a,$refs)!==$want){
			throw new RuntimeException('Mismatch '.$t);
		}
		$n++;
	}
}
echo"$n null reference checks passed\n";
