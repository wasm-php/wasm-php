<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
$dir=sys_get_temp_dir().'/wasm-php-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
$wasm=fn($v)=>"\0asm\1\0\0\0".$sec(1,"\1\x60\0\1\x7f").$sec(3,"\1\0").$sec(7,"\1\3run\0\0").$sec(10,"\1\4\0\x41".chr($v)."\x0b");
try{
	$path="$dir/input.wasm";
	file_put_contents($path,$wasm(7));
	$r=new \Wasm\Runtime("$dir/cache");
	if($r->load($path)->invoke('run')!==7){
		throw new Exception('Cold load');
	}
	$files=array_values(array_filter(glob("$dir/cache/*.php"),fn($p)=>basename($p)!=="runtime.php"));
	$mtime=filemtime($files[0]);
	if($r->load($path)->invoke('run')!==7||array_values(array_filter(glob("$dir/cache/*.php"),fn($p)=>basename($p)!=="runtime.php"))!==$files||filemtime($files[0])!==$mtime){
		throw new Exception('Warm load');
	}
	$lock=fopen($files[0].".lock","c");
	if(!flock($lock,LOCK_EX|LOCK_NB)){
		throw new Exception("Test lock");
	}
	try{
		if($r->load($path)->invoke("run")!==7){
			throw new Exception("Locked warm hit");
		}
	}finally{
		fclose($lock);
	}
	file_put_contents($path,$wasm(9));
	touch($path,$mtime+2);
	if($r->load($path)->invoke('run')!==9||count(array_values(array_filter(glob("$dir/cache/*.php"),fn($p)=>basename($p)!=="runtime.php")))!==1){
		throw new Exception('Changed input');
	}
	foreach([0700,0750,0751,0770,02770,0701,0777,0755]as$mode){
		chmod("$dir/cache",$mode);
		clearstatcache(true,"$dir/cache");
		if((new \Wasm\Runtime("$dir/cache"))->load($path)->invoke('run')!==9){
			throw new Exception('Writable mode warm load');
		}
	}
	chmod("$dir/cache",0500);
	clearstatcache(true,"$dir/cache");
	if(!is_writable("$dir/cache")){
		$rejected=false;
		try{
			new \Wasm\Runtime("$dir/cache");
		}catch(RuntimeException$e){
			$rejected=true;
		}
		if(!$rejected){
			throw new Exception('Nonwritable directory accepted');
		}
	}
	chmod("$dir/cache",0751);
	clearstatcache(true,"$dir/cache");
	foreach(glob("$dir/cache/*")as$p){
		unlink($p);
	}
	$r=new \Wasm\Runtime("$dir/cache");
	if($r->load($path)->invoke('run')!==9||$r->load($path)->invoke('run')!==9){
		throw new Exception('0751 cold/warm load');
	}
	echo"On-demand cold/warm, timestamp invalidation and cache permissions passed\n";
}finally{
	foreach(glob("$dir/cache/*")as$p){
		unlink($p);
	}rmdir("$dir/cache");
	unlink("$dir/input.wasm");
	rmdir($dir);
}
