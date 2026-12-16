<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler\Frontend;
use Wasm\Exception;
use Wasm\ValidationException;
$cases=[
	["\1\x4f\0\x60\0\0",null,null],
	["\1\x4e\2\x4f\0\x60\1\x63\1\0\x60\1\x63\0\0",null,null],
	["\1\x4f\1\0\x60\0\0",ValidationException::class,'Invalid supertype index'],
	["\1\x4f\2\0\0\x60\0\0",ValidationException::class,'Multiple supertypes'],
	["\1\x50\0\x60\0\0",null,null],
	["\2\x60\0\0\x4f\1\0\x60\0\0",ValidationException::class,'Cannot extend final type'],
	["\2\x50\0\x60\0\0\x4f\1\0\x60\0\0",null,null],
	["\2\x50\0\x60\1\x64\x70\1\x70\x4f\1\0\x60\1\x70\1\x64\x70",null,null],
	["\2\x50\0\x60\1\x70\0\x4f\1\0\x60\1\x64\x70\0",ValidationException::class,'Invalid function subtype parameter'],
	["\2\x50\0\x60\0\1\x64\x70\x4f\1\0\x60\0\1\x70",ValidationException::class,'Invalid function subtype result'],
];
foreach($cases as[$types,$class,$message]){
	try{
		new Frontend("\0asm\1\0\0\0\1".chr(strlen($types)).$types);
	}catch(Exception$e){
		if($class!==null&&get_class($e)===$class&&$e->getMessage()===$message){
			continue;
		}
		throw$e;
	}
	if($class!==null){
		throw new RuntimeException('Unexpected acceptance');
	}
}
echo"Explicit final type decoding: 10 cases passed\n";
