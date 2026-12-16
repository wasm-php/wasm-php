<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Compiler;
use Wasm\CompilerConfig;
use Wasm\Compiler\ResourceLimitException;
function leb(int$n):string{
	$s='';
	do{
		$b=$n&127;
		$n>>=7;
		$s.=chr($b|($n?128:0));
	}while($n);
	return$s;
}
function sec(int$id,string$s):string{
	return chr($id).leb(strlen($s)).$s;
}
function module(int$groups,int$size):string{
	$body=leb($groups).str_repeat(leb($size)."\x7f",$groups)."\x41\x07\x0b";
	return"\0asm\1\0\0\0".sec(1,"\1\x60\0\1\x7f").sec(3,"\1\0").sec(7,"\1\3run\0\0").sec(10,"\1".leb(strlen($body)).$body);
}
$d=sys_get_temp_dir().'/wasm-compile-security-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	$bytes=module(1000,0);
	try{
		(new Compiler(new CompilerConfig(max_structural_work:100)))->transpile_bytes($bytes,"$d/rejected.php");
		throw new Exception('Zero-size groups bypassed work budget');
	}catch(ResourceLimitException$e){
	}
	if(file_exists("$d/rejected.php")||file_exists("$d/runtime.php")){
		throw new Exception('Rejected compilation published output');
	}
	foreach([[1000,0],[1000,1],[1,1000]]as$i=>[$g,$n]){
		(new Compiler())->transpile_bytes(module($g,$n),"$d/$i.php");
		if((require"$d/$i.php")()->invoke('run')!==7){
			throw new Exception('Valid local declarations changed');
		}
	}
	echo"Compile security regression passed\n";
}finally{
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
