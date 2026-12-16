<?php
require __DIR__.'/../autoload.php';
use Wasm\Compiler\Frontend;
$types="\x05\x60\x01\x63\x00\x00\x60\x01\x63\x01\x00\x60\x01\x64\x02\x00\x4e\x02\x60\x01\x63\x03\x00\x60\x00\x00\x50\x00\x60\x01\x63\x05\x00";
$f=new Frontend("\0asm\1\0\0\0\1".chr(strlen($types)).$types);
$m=new ReflectionMethod($f,'reference_subtype');
foreach([[0,1,true],[1,0,true],[0,2,false],[0,3,false],[0,5,false],[3,4,false]]as[$a,$b,$expected]){
	if($m->invoke($f,0x20000+$a,0x20000+$b)!==$expected){
		throw new RuntimeException("Incorrect equivalence $a $b");
	}
}
echo"Recursive equivalence: 6 cases passed\n";
