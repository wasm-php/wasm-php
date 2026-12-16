<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
foreach(['Wasm\\ModuleInstance','Wasm\\Runtime','ModuleInstance','WasmModuleInterpreter','WasmModuleCompilerPolicy','WasmModuleCompilerCache','WasmRuntime']as$name){
	if(class_exists($name,false)||trait_exists($name,false)){
		throw new LogicException('Unexpected legacy dependency: '.$name);
	}
}
try{
	new \Wasm\Compiler\Frontend('invalid');
	throw new LogicException('Invalid input accepted');
}catch(\Wasm\Compiler\Exception$expected){
}
echo"Frontend isolation passed\n";
foreach([['050201',\Wasm\Compiler\ValidationException::class],['0480',\Wasm\Compiler\DecodeException::class]]as[$limits,$expected]){
	$payload=hex2bin('0170'.$limits);
	try{
		new \Wasm\Compiler\Frontend("\0asm\1\0\0\0".chr(4).chr(strlen($payload)).$payload);
		throw new LogicException('Table64 accepted');
	}catch(\Wasm\Compiler\Exception$e){
		if(!($e instanceof$expected)){
			throw$e;
		}
	}
}
$payload=hex2bin('01700400');
new \Wasm\Compiler\Frontend("\0asm\1\0\0\0".chr(4).chr(strlen($payload)).$payload);
echo"Table64 limit decoding passed\n";
foreach(['050201'=>\Wasm\Compiler\ValidationException::class,'0480'=>\Wasm\Compiler\DecodeException::class,'0200'=>\Wasm\Compiler\DecodeException::class]as$limits=>$expected){
	$payload=hex2bin('01'.$limits);
	try{
		new \Wasm\Compiler\Frontend("\0asm\1\0\0\0".chr(5).chr(strlen($payload)).$payload);
		throw new LogicException('Unsupported memory accepted');
	}catch(\Wasm\Compiler\Exception$e){
		if(get_class($e)!==(new ReflectionClass($expected))->getName()){
			throw$e;
		}
	}
}
$payload=hex2bin('010400');
new \Wasm\Compiler\Frontend("\0asm\1\0\0\0".chr(5).chr(strlen($payload)).$payload);
echo"Memory limit decoding passed\n";
foreach([[5,"0100808080808000"],[2,"0100000200808080808000"]]as[$section,$hex]){
	$payload=hex2bin($hex);
	new \Wasm\Compiler\Frontend("\0asm\1\0\0\0".chr($section).chr(strlen($payload)).$payload);
}
foreach([[5,"01008080808010"],[2,"01000002008080808010"]]as[$section,$hex]){
	$payload=hex2bin($hex);
	try{
		new \Wasm\Compiler\Frontend("\0asm\1\0\0\0".chr($section).chr(strlen($payload)).$payload);
		throw new LogicException("Oversized memory accepted");
	}catch(\Wasm\Compiler\ValidationException$expected){
	}
}
foreach([[5,'0100'.str_repeat('80',10).'00'],[2,'0100000200'.str_repeat('80',10).'00'],[9,'0108'],[11,'0103']]as[$section,$hex]){
	$payload=hex2bin($hex);
	try{
		new \Wasm\Compiler\Frontend("\0asm\1\0\0\0".chr($section).chr(strlen($payload)).$payload);
		throw new LogicException('Malformed declaration accepted');
	}catch(\Wasm\Compiler\DecodeException$expected){
	}
}
echo"Malformed limits and segment flags passed\n";
try{
	new \Wasm\Compiler\Frontend(hex2bin('0061736d0100000003020100'));
	throw new LogicException('Unknown function type accepted');
}catch(\Wasm\Compiler\ValidationException$expected){
}
foreach(['ff'=>\Wasm\Compiler\DecodeException::class,'41'=>\Wasm\Compiler\ValidationException::class]as$end=>$expected){
	try{
		new \Wasm\Compiler\Frontend(hex2bin('0061736d010000000606017000d070'.$end));
		throw new LogicException('Invalid reference initializer accepted');
	}catch(\Wasm\Compiler\Exception$e){
		if(get_class($e)!==(new ReflectionClass($expected))->getName()){
			throw$e;
		}
	}
}
echo"Function type and reference initializer validation passed\n";
$frontend=new \Wasm\Compiler\Frontend(hex2bin('0061736d0100000002080101650167037000060601700023000b'));
if(!str_contains($frontend->export_initialization(),'new GlobalValue($this->globals[0][0]->get(),false,0x70)')){
	throw new LogicException('Imported reference lost');
}
echo"Imported function reference initializer passed\n";
foreach(['6fd06f'=>true,'6fd070'=>false,'70d06f'=>false]as$hex=>$valid){
	$payload=hex2bin('0105'.substr($hex,0,2).'01'.substr($hex,2).'0b');
	try{
		new \Wasm\Compiler\Frontend("\0asm\1\0\0\0".chr(9).chr(strlen($payload)).$payload);
		if(!$valid){
			throw new LogicException('Mismatched reference accepted');
		}
	}catch(\Wasm\Compiler\ValidationException$e){
		if($valid){
			throw$e;
		}
	}
}
echo"Reference element heap type validation passed\n";
foreach(['d0ef7f'=>true,'d070'=>false,'d26f'=>false]as$hex=>$valid){
	$payload=hex2bin('016f00'.$hex.'0b');
	try{
		new \Wasm\Compiler\Frontend("\0asm\1\0\0\0".chr(6).chr(strlen($payload)).$payload);
		if(!$valid){
			throw new LogicException('Invalid externref initializer accepted');
		}
	}catch(\Wasm\Compiler\ValidationException$e){
		if($valid){
			throw$e;
		}
	}
}
$frontend=new \Wasm\Compiler\Frontend(hex2bin('0061736d0100000002080101650167036f000606016f0023000b'));
if(!str_contains($frontend->export_initialization(),'$this->read_global(0)')){
	throw new LogicException('Imported externref lost');
}
echo"External reference global initialization passed\n";
foreach(['014000700001d0700b'=>true,'0140006f0001d06f0b'=>true,'014000700001d06f0b'=>false]as$hex=>$valid){
	$payload=hex2bin($hex);
	try{
		$f=new \Wasm\Compiler\Frontend("\0asm\1\0\0\0".chr(4).chr(strlen($payload)).$payload);
		if(!$valid||!str_contains($f->export_initialization(),'$table[$j]=$value')){
			throw new LogicException('Table initializer validation failed');
		}
	}catch(\Wasm\Compiler\ValidationException$e){
		if($valid){
			throw$e;
		}
	}
}
try{
	new \Wasm\Compiler\Frontend(hex2bin('0061736d010000000403014001'));
	throw new LogicException('Invalid table prefix accepted');
}catch(\Wasm\Compiler\DecodeException$e){
}
echo"Explicit table initializers passed\n";
foreach(['8080808010'=>\Wasm\Compiler\DecodeException::class,'01'=>\Wasm\Compiler\ValidationException::class,'c07f'=>null]as$hex=>$expected){
	$body=hex2bin('0002'.$hex.'0b0b');
	$wasm=hex2bin('0061736d0100000001040160000003020100').chr(10).chr(strlen($body)+2).chr(1).chr(strlen($body)).$body;
	try{
		new \Wasm\Compiler\Frontend($wasm);
		if($expected!==null){
			throw new LogicException('Invalid block type accepted');
		}
	}catch(\Wasm\Compiler\Exception$e){
		if($expected===null||get_class($e)!==(new ReflectionClass($expected))->getName()){
			throw$e;
		}
	}
}
echo"Block type decoding passed\n";
$body=hex2bin('00fc120b');
$wasm=hex2bin('0061736d0100000001040160000003020100').chr(10).chr(strlen($body)+2).chr(1).chr(strlen($body)).$body;
try{
	new \Wasm\Compiler\Frontend($wasm);
	throw new LogicException('Unknown bulk opcode accepted');
}catch(\Wasm\Compiler\DecodeException$expected){
}
echo"Unknown bulk opcode rejection passed\n";
foreach(['fd9402','fdff7f']as$hex){
	$body=hex2bin('00'.$hex.'0b');
	$wasm=hex2bin('0061736d0100000001040160000003020100').chr(10).chr(strlen($body)+2).chr(1).chr(strlen($body)).$body;
	try{
		new \Wasm\Compiler\Frontend($wasm);
		throw new LogicException('Unknown SIMD opcode accepted');
	}catch(\Wasm\Compiler\DecodeException$expected){
	}
}
echo"Unknown SIMD opcode rejection passed\n";
foreach(['fc0800','fc0a00','fc0c00','fc0e00']as$hex){
	$body=hex2bin('00'.$hex);
	$wasm=hex2bin('0061736d0100000001040160000003020100').chr(10).chr(strlen($body)+2).chr(1).chr(strlen($body)).$body;
	try{
		new \Wasm\Compiler\Frontend($wasm);
		throw new LogicException('Truncated bulk instruction accepted');
	}catch(\Wasm\Compiler\DecodeException$expected){
	}
}
echo"Truncated bulk operands rejected before validation\n";
foreach(range(84,91)as$sub){
	$body="\0\xfd".chr($sub)."\0\0";
	$wasm=hex2bin('0061736d0100000001040160000003020100').chr(10).chr(strlen($body)+2).chr(1).chr(strlen($body)).$body;
	try{
		new \Wasm\Compiler\Frontend($wasm);
		throw new LogicException('Truncated SIMD lane accepted');
	}catch(\Wasm\Compiler\DecodeException$expected){
	}
}
echo"Truncated SIMD memory lane operands rejected\n";
foreach(['1c02','1c027f']as$hex){
	$body=hex2bin('00'.$hex);
	$wasm=hex2bin('0061736d0100000001040160000003020100').chr(10).chr(strlen($body)+2).chr(1).chr(strlen($body)).$body;
	try{
		new \Wasm\Compiler\Frontend($wasm);
		throw new LogicException('Truncated select accepted');
	}catch(\Wasm\Compiler\DecodeException$expected){
	}
}
foreach(['1c00','1c027f7f']as$hex){
	$body=hex2bin('00'.$hex.'0b');
	$wasm=hex2bin('0061736d0100000001040160000003020100').chr(10).chr(strlen($body)+2).chr(1).chr(strlen($body)).$body;
	try{
		new \Wasm\Compiler\Frontend($wasm);
		throw new LogicException('Invalid select accepted');
	}catch(\Wasm\Compiler\ValidationException$expected){
	}
}
echo"Typed select vector validation passed\n";
foreach(['05','0240050b','044005050b']as$hex){
	$body=hex2bin('00'.$hex.'0b');
	$wasm=hex2bin('0061736d0100000001040160000003020100').chr(10).chr(strlen($body)+2).chr(1).chr(strlen($body)).$body;
	try{
		new \Wasm\Compiler\Frontend($wasm);
		throw new LogicException('Misplaced else accepted');
	}catch(\Wasm\Compiler\DecodeException$expected){
	}
}
echo"Misplaced else rejection passed\n";
foreach(range(0xc5,0xcf)as$op){
	$body="\0".chr($op)."\x0b";
	$wasm=hex2bin('0061736d0100000001040160000003020100').chr(10).chr(strlen($body)+2).chr(1).chr(strlen($body)).$body;
	try{
		new \Wasm\Compiler\Frontend($wasm);
		throw new LogicException('Reserved opcode accepted');
	}catch(\Wasm\Compiler\DecodeException$expected){
	}
}
echo"Reserved numeric opcode rejection passed\n";
foreach(range(0xe0,0xfa)as$op){
	$body="\0".chr($op)."\x0b";
	$wasm=hex2bin('0061736d0100000001040160000003020100').chr(10).chr(strlen($body)+2).chr(1).chr(strlen($body)).$body;
	try{
		new \Wasm\Compiler\Frontend($wasm);
		throw new LogicException('Reserved extension opcode accepted');
	}catch(\Wasm\Compiler\DecodeException$expected){
	}
}
echo"Reserved extension opcode rejection passed\n";
foreach(['4100','4200','4300000000','440000000000000000','fd0c'.str_repeat('00',16)]as$hex){
	$body=hex2bin('00'.$hex.'d11a0b');
	$wasm=hex2bin('0061736d0100000001040160000003020100').chr(10).chr(strlen($body)+2).chr(1).chr(strlen($body)).$body;
	try{
		new \Wasm\Compiler\Frontend($wasm);
		throw new LogicException('Non-reference operand accepted');
	}catch(\Wasm\Compiler\ValidationException$expected){
	}
}
echo"ref.is_null operand validation passed\n";
foreach([['017000808080808000',true],['0170008080808010',false],['017001008080808010',false]]as[$hex,$valid]){
	$payload=hex2bin($hex);
	try{
		new \Wasm\Compiler\Frontend("\0asm\1\0\0\0".chr(4).chr(strlen($payload)).$payload);
		if(!$valid){
			throw new LogicException('Oversized table accepted');
		}
	}catch(\Wasm\Compiler\ValidationException$e){
		if($valid){
			throw$e;
		}
	}
}
foreach([['6000017f','010000',\Wasm\ValidationException::class],['600000','010001',\Wasm\ValidationException::class],['600000','010100',\Wasm\DecodeException::class]]as[$type,$tag,$expected]){
	$t=hex2bin($type);
	$t="\1".$t;
	$g=hex2bin($tag);
	try{
		new \Wasm\Compiler\Frontend("\0asm\1\0\0\0".chr(1).chr(strlen($t)).$t.chr(13).chr(strlen($g)).$g);
		throw new LogicException('Invalid tag accepted');
	}catch(\Wasm\Exception$e){
		if(!$e instanceof$expected){
			throw$e;
		}
	}
}
echo"Tag declaration validation passed\n";
$binary=hex2bin('0061736d01000000010401600000030201000a0a01080101640020001a0b');
try{
	new \Wasm\Compiler\Frontend($binary);
	throw new LogicException('Uninitialized indexed reference accepted');
}catch(\Wasm\Compiler\ValidationException$e){
	if(!str_contains($e->getMessage(),'Uninitialized local')){
		throw$e;
	}
}
echo"Indexed reference initialization passed\n";
new \Wasm\Compiler\Frontend(hex2bin("0061736d01000000010401600000030201000a1c011a00027c027d0041000e0100010b1a4400000000000000000b1a0b"));
try{
	new \Wasm\Compiler\Frontend(hex2bin("0061736d01000000010401600000030201000a20011e00027c027d430000000041000e0100010b1a4400000000000000000b1a0b"));
	throw new LogicException("Invalid branch table accepted: invalid");
}catch(\Wasm\Compiler\ValidationException$expected){
}
try{
	new \Wasm\Compiler\Frontend(hex2bin("0061736d01000000010401600000030201000a120110000240027d0041000e0100010b1a0b0b"));
	throw new LogicException("Invalid branch table accepted: arity");
}catch(\Wasm\Compiler\ValidationException$expected){
}
echo"Branch table polymorphism passed\n";
