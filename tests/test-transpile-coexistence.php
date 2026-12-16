<?php
declare(strict_types=1);
$dir=sys_get_temp_dir().'/wasm-coexist-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
function child(array$args):void{
	passthru(implode(' ',array_map('escapeshellarg',$args)),$status);
	if($status!==0){
		throw new RuntimeException('Child failed: '.$status);
	}
}
try{
	$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
	foreach([7,9]as$v){
		$wasm="\0asm\1\0\0\0".$sec(1,"\1\x60\0\1\x7f").$sec(3,"\1\0").$sec(7,"\1\3run\0\0").$sec(10,"\1\4\0\x41".chr($v)."\x0b");
		file_put_contents("$dir/$v.wasm",$wasm);
		if($v===9){
			$runtime_hash=hash_file("sha256","$dir/runtime.php");
			touch("$dir/runtime.php",1234567890);
		}
		child(array_merge([PHP_BINARY,'-n',__DIR__.'/../bin/wasm2php',"$dir/$v.wasm",'-o',"$dir/$v.php"],[]));
	}
	if(file_get_contents("$dir/runtime.php")!==file_get_contents(__DIR__.'/../src/Runtime/runtime.php')){
		throw new Exception('Runtime source transformed');
	}
	if(filemtime("$dir/runtime.php")!==1234567890||hash_file("sha256","$dir/runtime.php")!==$runtime_hash){
		throw new Exception("Runtime not reused");
	}
	file_put_contents("$dir/run.php",<<<'CODE'
<?php
$a=require __DIR__.'/7.php';$b=require __DIR__.'/9.php';$c=require __DIR__.'/7.php';
if(!preg_match("/namespace Wasm\\\\M([a-f0-9]{64}) /",file_get_contents(__DIR__."/7.php"),$x)||!preg_match("/namespace Wasm\\\\M([a-f0-9]{64}) /",file_get_contents(__DIR__."/9.php"),$y)||$x[1]===$y[1])throw new Exception('Namespace collision');
foreach([[$a,7],[$b,9],[$c,7],[$a,7]] as [$f,$v])if($f()->invoke('run')!==$v)throw new Exception('Wrong module');
echo "Coexistence passed\n";
CODE);
	child([PHP_BINARY,'-n',"$dir/run.php"]);
	file_put_contents("$dir/conflict.php",'<?php namespace Wasm { class ModuleInstance {} } namespace {  try {require __DIR__."/7.php"; throw new Exception("Missing collision check");} catch(LogicException $e){if(!str_contains($e->getMessage(),"Conflicting runtime class"))throw $e;} echo "Conflict rejected\n"; }');
	child([PHP_BINARY,'-n',"$dir/conflict.php"]);
	require __DIR__.'/../autoload.php';
	file_put_contents("$dir/runtime.php",'<?php // incompatible');
	try{
		(new \Wasm\Compiler())->transpile("$dir/7.wasm","$dir/rejected.php");
		throw new Exception('Accepted incompatible runtime');
	}catch(RuntimeException$e){
		if(!str_contains($e->getMessage(),'Incompatible or modified')){
			throw$e;
		}
	}
	if(file_exists("$dir/rejected.php")||file_get_contents("$dir/runtime.php")!=='<?php // incompatible'){
		throw new Exception('Runtime overwritten');
	}
	echo"Shared runtime reuse and incompatible file rejection passed\n";
}finally{
	foreach(glob($dir.'/*')as$p){
		unlink($p);
	}rmdir($dir);
}
