<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Runtime;
$s=fn($id,$v)=>chr($id).chr(strlen($v)).$v;
$b=fn($v)=>chr(strlen($v)+2)."\0".$v."\x0b";
$h="\0asm\1\0\0\0".$s(1,"\3\x5f\1\x7f\1\x60\0\1\x64\0\x60\1\x64\0\1\x64\0");
$d=sys_get_temp_dir().'/wasm-cross-gc-'.bin2hex(random_bytes(8));
mkdir($d,0700);
try{
	file_put_contents("$d/p.wasm",$h.$s(3,"\1\1").$s(7,"\1\4make\0\0").$s(10,"\1".$b("\x41\7\xfb\0\0")));
	file_put_contents("$d/c.wasm",$h.$s(2,"\1\1m\4make\0\1").$s(3,"\2\1\2").$s(7,"\2\4make\0\1\4edit\0\2").$s(10,"\2".$b("\x10\0").$b("\x20\0\x41\x2a\xfb\5\0\0\x20\0")));
	foreach([null,"$d/cache"]as$a){
		foreach([null,"$d/cache"]as$c){
			$p=(new Runtime($a))->load("$d/p.wasm");
			$m=(new Runtime($c))->load("$d/c.wasm",['m'=>$p->link_exports()]);
			$v=$m->invoke('make');
			$ref=WeakReference::create($v);
			$owner=WeakReference::create($v->owner);
			if($v->fields[0]!==7||$m->invoke('edit',[$v])!==$v||$v->fields[0]!==42){
				throw new RuntimeException('GC identity or mutation');
			}
			unset($p,$m);
			gc_collect_cycles();
			if($owner->get()===null){
				throw new RuntimeException('Owner lost');
			}
			unset($v);
			gc_collect_cycles();
			if($ref->get()!==null||$owner->get()!==null){
				throw new RuntimeException('GC retained');
			}
			echo($a===null?'I':'A').($c===null?'I':'A')." GC passed\n";
		}
	}
}finally{
	foreach(glob("$d/cache/*")?:[]as$p){
		unlink($p);
	}
	if(is_dir("$d/cache")){
		rmdir("$d/cache");
	}
	foreach(glob("$d/*")as$p){
		unlink($p);
	}rmdir($d);
}
