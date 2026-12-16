<?php
require __DIR__.'/../autoload.php';
use Wasm\Compiler\Frontend;
use Wasm\ValidationException;
$cases=[
	["\x50\0\x5f\1\x7f\1\x4f\1\0\x5f\2\x7f\1\x7e\0",true],
	["\x50\0\x5f\1\x6e\0\x4f\1\0\x5f\1\x6b\0",true],
	["\x50\0\x5e\x6e\0\x4f\1\0\x5e\x6b\0",true],
	["\x50\0\x5e\x6e\1\x4f\1\0\x5e\x6b\1",false],
	["\x50\0\x5f\1\x7f\1\x4f\1\0\x5f\0",false],
	["\x50\0\x5e\x7f\1\x4f\1\0\x5e\x7f\0",false],
	["\x50\0\x5e\x78\0\x4f\1\0\x5e\x77\0",false],
	["\x5e\x7f\0\x4f\1\0\x5e\x7f\0",false],
	["\x50\0\x5e\x7f\0\x4f\1\0\x5f\1\x7f\0",false],
];
foreach($cases as$i=>[$raw,$ok]){
	$types="\2".$raw;
	try{
		$f=new Frontend("\0asm\1\0\0\0\1".chr(strlen($types)).$types);
		if(!$ok){
			throw new RuntimeException("Invalid case $i accepted");
		}
		if($f->type_metadata()[1]['supertype']!==0){
			throw new RuntimeException('Lost parent');
		}
	}catch(ValidationException$e){
		if($ok){
			throw$e;
		}
	}
}
echo"Composite inheritance: 9 cases passed\n";
