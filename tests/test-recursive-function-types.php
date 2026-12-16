<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler\Frontend;
use Wasm\CompilerConfig;
use Wasm\Compiler\ValidationException;
$check=static function(string$types,bool$valid):void{
	$bytes="\0asm\1\0\0\0\1".chr(strlen($types)).$types;
	try{
		new Frontend($bytes,new CompilerConfig());
	}catch(ValidationException$e){
		if(!$valid&&str_contains($e->getMessage(),'Unknown heap type')){
			return;
		}
		throw$e;
	}
	if(!$valid){
		throw new RuntimeException('Invalid forward reference accepted');
	}
};
$check("\1\x4e\2\x60\1\x63\1\0\x60\1\x63\0\0",true);
$check("\1\x60\1\x63\0\0",true);
$check("\2\x60\1\x63\1\0\x60\0\0",false);
$check("\1\x4e\1\x60\1\x63\1\0",false);
$check("\2\x4e\2\x60\0\0\x60\0\0\x60\1\x64\1\0",true);
echo"Recursive function type decoding: 5 cases passed\n";
