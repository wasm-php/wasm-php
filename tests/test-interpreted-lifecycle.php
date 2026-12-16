<?php
declare(strict_types=1);
require __DIR__.'/../autoload.php';
use Wasm\Runtime;
function check_life(bool$ok,string$message):void{
	if(!$ok){
		throw new RuntimeException($message);
	}
}
function leb_life(int$n):string{
	$s='';
	do{
		$b=$n&127;
		$n>>=7;
		$s.=chr($b|($n?128:0));
	}while($n);
	return$s;
}
$sec=fn($id,$s)=>chr($id).leb_life(strlen($s)).$s;
$body=fn($s,$locals="\0")=>leb_life(strlen($locals.$s)+1).$locals.$s."\x0b";
$types="\5\x4e\1\x5f\1\x63\0\1\x5e\x63\0\1\x60\0\1\x64\0\x60\0\0\x60\1\x63\0\0";
$types[0]="\7";
$types.="\x60\0\1\x64\1\x60\0\1\x63\0";
$cycle="\xd0\0\xfb\0\0\x22\0\x20\0\xfb\5\0\0\x20\0\xd4";
$exports='';
foreach(['cycle','array','root','clear','exception']as$i=>$name){
	$exports.=chr(strlen($name)).$name."\0".chr($i);
}
$code="\5".$body($cycle,"\1\1\x63\0").$body("\x10\0\x41\x10\xfb\6\1").$body("\x10\0\x22\0\x24\0\x20\0\xd4","\1\1\x63\0").$body("\xd0\0\x24\0").$body("\x02\x63\0\x1f\x40\1\0\0\0\x10\0\x08\0\x0b\x00\x0b");
$wasm="\0asm\1\0\0\0".$sec(1,$types).$sec(3,"\5\2\5\2\3\6").$sec(13,"\1\0\4").$sec(6,"\1\x63\0\1\xd0\0\x0b").$sec(7,"\5".$exports).$sec(10,$code);
$d=sys_get_temp_dir().'/wasm-life-'.bin2hex(random_bytes(8));
mkdir($d,0700);
file_put_contents("$d/test.wasm",$wasm);
gc_enable();
try{
	foreach([null,"$d/cache"]as$cache){
		$r=new Runtime($cache);
		$before=scandir($d);
		$m=$r->load("$d/test.wasm");
		foreach(['cycle','array','exception']as$name){
			for($batch=0;$batch<5;$batch++){
				$refs=[];
				for($i=0;$i<500;$i++){
					$v=$m->invoke($name);
					check_life(is_object($v),"$name result");
					$refs[]=WeakReference::create($v);
					if($name==='array'){
						$refs[]=WeakReference::create($v->elements[0]);
					}
					unset($v);
				}
				gc_collect_cycles();
				foreach($refs as$ref){
					check_life($ref->get()===null,"$name retained object");
				}
				unset($refs,$ref);
			}
			echo($cache===null?'Interpreter':'AOT')." $name: 2500 allocations released\n";
		}
		$v=$m->invoke('root');
		$ref=WeakReference::create($v);
		unset($v);
		gc_collect_cycles();
		check_life($ref->get()!==null,'Live global lost');
		$m->invoke('clear');
		gc_collect_cycles();
		check_life($ref->get()===null,'Cleared global retained');
		$ref=WeakReference::create($m);
		unset($m);
		gc_collect_cycles();
		check_life($ref->get()===null,'Module retained');
		if($cache===null){
			check_life(scandir($d)===$before,'Unexpected file');
		}
		echo"GlobalValue root and module reclamation passed\n";
	}
}finally{
	foreach(glob("$d/cache/*")?:[]as$f){
		unlink($f);
	}
	if(is_dir("$d/cache")){
		rmdir("$d/cache");
	}unlink("$d/test.wasm");
	rmdir($d);
}
