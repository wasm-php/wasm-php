<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
require_once __DIR__."/../src/Compiler/shared.php";
use Wasm\Compiler\Frontend;
use Wasm\Compiler\ReferenceSubtyping;
$probe=new class{
	use ReferenceSubtyping;
	public function sub(int$a,int$b):bool{
		return$this->reference_subtype($a,$b);
	}
};
$n=0;
foreach([0x6a,0x6b,0x6c,0x6d,0x6e,0x71,0x72,0x73]as$t){
	foreach([chr($t),"\x63".chr($t),"\x64".chr($t)]as$ref){
		$types="\1\x60\1".$ref."\0";
		new Frontend("\0asm\1\0\0\0\1".chr(strlen($types)).$types);
		$n++;
	}
}
foreach([[0x6a,0x6e,true],[0x6c,0x6d,true],[0x71,0x6b,true],[0x72,0x6f,true],[0x73,0x70,true],[0x6e,0x6d,false],[0x6f,0x6e,false],[0x6a,0x16e,false],[0x16a,0x16e,true]]as[$a,$b,$expected]){
	if($probe->sub($a,$b)!==$expected){
		throw new RuntimeException('Subtype mismatch');
	}
	$n++;
}
echo"Abstract heap types: $n cases passed\n";
