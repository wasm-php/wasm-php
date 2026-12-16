<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
use Wasm\Compiler\DecodeException;
use Wasm\Compiler\Reader;
function enc(int$n):string{
	$s='';
	do{
		$b=$n&127;
		$n>>=7;
		$s.=chr($b|($n?128:0));
	}while($n);
	return$s;
}
function section(int$id,string$s):string{
	return chr($id).enc(strlen($s)).$s;
}
function namebytes(string$s):string{
	return enc(strlen($s)).$s;
}
function reject(callable$f):void{
	try{
		$f();
	}catch(DecodeException$e){
		return;
	}
	throw new Exception('Malformed binary accepted');
}
foreach(['leb','s33','u64','i64']as$method){
	$n=in_array($method,['u64','i64'])?10:5;
	reject(fn()=>(new Reader(str_repeat("\x80",$n)))->$method());
	reject(fn()=>(new Reader(str_repeat("\x80",$n-1)."\x40"))->$method());
	reject(fn()=>(new Reader("\x80"))->$method());
}
reject(fn()=>(new Reader("\x80\x00",0,1))->leb());
reject(fn()=>(new Reader("\x01\xff"))->name());
if((new Reader("\x80\x00"))->leb()!==0){
	throw new Exception('Valid padded LEB rejected');
}
$d=sys_get_temp_dir().'/wasm-binary-security-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	$header="\0asm\1\0\0\0";
	foreach(["\x01\x05\x00","\x00\x02\x01\xff","\x01\x01\x00\x01\x01\x00"]as$i=>$bad){
		reject(fn()=>(new Compiler())->transpile_bytes($header.$bad,"$d/bad$i.php"));
	}
	if(glob("$d/*")){
		throw new Exception('Invalid binary published files');
	}
	$name="quote'\\\"\n\0?><?php throw new \\Exception('injected'); // \$x";
	$mod="module'\\\0";
	$wasm=$header.section(1,"\1\x60\0\1\x7f").section(2,"\1".namebytes($mod).namebytes($name)."\0\0").section(7,"\1".namebytes($name)."\0\0");
	(new Compiler())->transpile_bytes($wasm,"$d/good.php");
	$m=(require"$d/good.php")([$mod=>[$name=>static fn()=>42]]);
	if($m->invoke($name)!==42){
		throw new Exception('Hostile name roundtrip failed');
	}
	echo"Binary and emitter security regression passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
