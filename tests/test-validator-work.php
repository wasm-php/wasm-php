<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler\Validator;
use Wasm\Compiler\ResourceLimitException;
$ops=array_fill(0,1000,[0x41,0]);
$ops[]=[0x41,0];
$ops[]=[0x0e,array_fill(0,100,0)];
$work=0;
$validator=new Validator([],[],[],[],static function(int$n)use(&$work){
	$work+=$n;
	if($work>10000){
		throw new ResourceLimitException('test work budget');
	}
});
try{
	$validator->validate($ops,[],[],[[0x7f]],[0x7f]);
	throw new Exception('Branch table copying bypassed work budget');
}catch(ResourceLimitException$e){
}
$validator=new Validator([],[],[],[],static function(int$n){});
$validator->validate($ops,[],[],[[0x7f]],[0x7f]);
echo"Validator work regression passed\n";
