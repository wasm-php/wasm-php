<?php
declare(strict_types=1);
$dir=sys_get_temp_dir().'/wasm-init-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try{
	$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
	$wasm="\0asm\1\0\0\0".$sec(1,"\1\x60\0\1\x7f").$sec(2,"\1\1e\1g\3\x7f\0").$sec(3,"\1\0").$sec(5,"\1\0\1").$sec(6,"\1\x7f\0\x23\0\x41\1\x6a\x0b").$sec(7,"\2\1f\0\0\1m\2\0").$sec(10,"\1\4\0\x23\1\x0b").$sec(11,"\1\0\x23\0\x0b\3abc");
	file_put_contents($dir.'/in.wasm',$wasm);
	passthru(implode(' ',array_map('escapeshellarg',[PHP_BINARY,'-n',__DIR__.'/../bin/wasm2php',$dir.'/in.wasm','-o',$dir.'/out.php'])),$status);
	if($status){
		throw new RuntimeException('transpile failed');
	}unlink($dir.'/in.wasm');
	file_put_contents($dir.'/run.php',<<<'CODE'
<?php
$f=require __DIR__.'/out.php';
foreach([3,17] as $offset){$m=$f(['e'=>['g'=>new \Wasm\GlobalValue($offset,false)]]);if($m->invoke('f')!==$offset+1 || $m->memory()->read($offset,3)!=='abc')throw new Exception('dynamic initializer');}
try{$f(['e'=>['g'=>new \Wasm\GlobalValue(65535,false)]]);throw new Exception('bounds bypass');}catch(\Wasm\MemoryAccessException $e){}
try{$f([]);throw new Exception('missing import bypass');}catch(\Wasm\LinkingException $e){}
echo "Dynamic initialization passed\n";
CODE);
	passthru(escapeshellarg(PHP_BINARY).' -n '.escapeshellarg($dir.'/run.php'),$status);
	if($status){
		throw new RuntimeException('worker failed');
	}
}finally{
	foreach(glob($dir.'/*')as$p){
		unlink($p);
	}rmdir($dir);
}
$dir=sys_get_temp_dir().'/wasm-ref-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try{
	$wasm=hex2bin('0061736d010000000105016000016f03020100070501016600000a07010500d0ef7f0b');
	file_put_contents($dir.'/in.wasm',$wasm);
	passthru(implode(' ',array_map('escapeshellarg',[PHP_BINARY,'-n',__DIR__.'/../bin/wasm2php',$dir.'/in.wasm','-o',$dir.'/out.php'])),$status);
	if($status){
		throw new RuntimeException('padded ref.null transpile failed');
	}
	$factory=require$dir.'/out.php';
	if($factory([])->invoke('f')!==null){
		throw new RuntimeException('padded ref.null result');
	}
	echo"Padded ref.null execution passed\n";
}finally{
	foreach(glob($dir.'/*')as$p){
		unlink($p);
	}rmdir($dir);
}
