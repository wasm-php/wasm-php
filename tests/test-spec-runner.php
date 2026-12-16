<?php
declare(strict_types=1);
require __DIR__.'/spec/run.php';
$dir=sys_get_temp_dir().'/wasm-spec-self-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try{
	foreach(["aot","interpreter"]as$backend){
		$sec=fn($id,$s)=>chr($id).chr(strlen($s)).$s;
		$header="\0asm\1\0\0\0";
		$wasm=$header.$sec(1,"\1\x60\0\1\x7f").$sec(3,"\2\0\0").$sec(7,"\2\3run\0\0\4trap\0\1").$sec(10,"\2\4\0\x41\x7f\x0b\3\0\0\x0b");
		file_put_contents("$dir/a.wasm",$wasm);
		file_put_contents("$dir/b.wasm",'bad');
		$action=fn($name)=>['type'=>'invoke','field'=>$name,'args'=>[]];
		$commands=[['type'=>'module','filename'=>'a.wasm'],['type'=>'register','as'=>'a'],['type'=>'assert_return','action'=>$action('run'),'expected'=>[['type'=>'i32','value'=>'4294967295']]],['type'=>'assert_trap','action'=>$action('trap'),'text'=>'unreachable'],['type'=>'assert_malformed','filename'=>'b.wasm','module_type'=>'binary']];
		foreach($commands as$i=>&$c){
			$c['line']=$i+1;
		}
		unset($c);
		file_put_contents("$dir/test.json",json_encode(['commands'=>$commands]));
		if(runSpec("$dir/test.json",$backend)!==['pass'=>5,'fail'=>0,'skip'=>0]){
			throw new RuntimeException('Runner positive cases');
		}
		$commands[2]['expected'][0]['value']='0';
		$commands[3]['text']='integer overflow';
		$commands[]=['type'=>'unknown','line'=>6];
		file_put_contents("$dir/test.json",json_encode(['commands'=>$commands]));
		if(runSpec("$dir/test.json",$backend)!==['pass'=>3,'fail'=>2,'skip'=>1]){
			throw new RuntimeException('Runner negative cases');
		}
		$refs=[];
		foreach(['18446744073709551615'=>-1,'9223372036854775808'=>PHP_INT_MIN,'-9223372036854775808'=>PHP_INT_MIN]as$s=>$v){
			if(bits((string)$s)!==$v){
				throw new RuntimeException('i64 bits');
			}
		}
		if(!matches(['type'=>'f32','value'=>'2147483648'],-0.0,$refs)||matches(['type'=>'f32','value'=>'2147483648'],0.0,$refs)||!matches(['type'=>'f64','value'=>'nan:canonical'],NAN,$refs)){
			throw new RuntimeException('Float bits');
		}
		$div=$header.$sec(1,"\1\x60\2\x7f\x7f\1\x7f").$sec(3,"\1\0").$sec(7,"\1\3div\0\0").$sec(10,"\1\7\0\x20\0\x20\1\x6d\x0b");
		file_put_contents("$dir/div.wasm",$div);
		$cmd=[['type'=>'module','filename'=>'div.wasm','line'=>1]];
		foreach([[1,0,'integer divide by zero'],[-2147483648,-1,'integer overflow']]as[$a,$b,$text]){
			$cmd[]=['type'=>'assert_trap','line'=>2,'text'=>$text,'action'=>['type'=>'invoke','field'=>'div','args'=>[['type'=>'i32','value'=>(string)$a],['type'=>'i32','value'=>(string)$b]]]];
		}
		file_put_contents("$dir/test.json",json_encode(['commands'=>$cmd]));
		if(runSpec("$dir/test.json",$backend)!==['pass'=>3,'fail'=>0,'skip'=>0]){
			throw new RuntimeException('Division traps');
		}
		$producer=$header.$sec(1,"\1\x60\0\1\x7f").$sec(3,"\1\0").$sec(6,"\1\x70\1\xd2\0\x0b").$sec(7,"\2\1g\3\0\1f\0\0").$sec(10,"\1\4\0\x41\x2a\x0b");
		$consumer=$header.$sec(1,"\1\x60\0\0").$sec(2,"\1\1p\1g\3\x70\1").$sec(3,"\1\0").$sec(7,"\1\5clear\0\0").$sec(10,"\1\6\0\xd0\x70\x24\0\x0b");
		file_put_contents("$dir/p.wasm",$producer);
		file_put_contents("$dir/c.wasm",$consumer);
		if($backend==='aot'){
			$compiler=new Wasm\Compiler();
			$compiler->transpile("$dir/p.wasm","$dir/p.php");
			$compiler->transpile("$dir/c.wasm","$dir/c.php");
			$p=(require"$dir/p.php")([]);
			$c=(require"$dir/c.php")(['p'=>$p->link_exports()]);
			if(!$p->global('g')->get()instanceof Wasm\FunctionRef){
				throw new RuntimeException('Function reference global linking');
			}
			$c->invoke('clear',[]);
			if($p->global('g')->get()!==null){
				throw new RuntimeException('Shared function reference global mutation');
			}
		}
		$overflow=$header.$sec(1,"\1\x60\0\0").$sec(3,"\1\0").$sec(10,"\1\x0a\2\xff\xff\xff\xff\x0f\x7f\2\x7e\x0b");
		file_put_contents("$dir/overflow.wasm",$overflow);
		$cmd=[['type'=>'assert_malformed','filename'=>'overflow.wasm','module_type'=>'binary','line'=>1,'text'=>'too many locals']];
		file_put_contents("$dir/test.json",json_encode(['commands'=>$cmd]));
		if(runSpec("$dir/test.json",$backend)!==['pass'=>1,'fail'=>0,'skip'=>0]){
			throw new RuntimeException('Local declaration overflow');
		}
		file_put_contents("$dir/element.wasm",$header.$sec(9,"\1\5\x7f\0"));
		file_put_contents("$dir/test.json",json_encode(['commands'=>[['type'=>'assert_malformed','filename'=>'element.wasm','module_type'=>'binary','line'=>1,'text'=>'malformed reference type']]]));
		if(runSpec("$dir/test.json",$backend)!==['pass'=>1,'fail'=>0,'skip'=>0]){
			throw new RuntimeException('Malformed element reference type');
		}
		foreach([["\x80\x80\x80\x80\x08",'assert_invalid'],["\x80\x80\x80\x80\x70",'assert_malformed']]as[$heap,$kind]){
			file_put_contents("$dir/heap.wasm",$header.$sec(1,"\1\x60\1\x63".$heap."\0"));
			file_put_contents("$dir/test.json",json_encode(['commands'=>[['type'=>$kind,'filename'=>'heap.wasm','line'=>1]]]));
			if(runSpec("$dir/test.json",$backend)!==['pass'=>1,'fail'=>0,'skip'=>0]){
				throw new RuntimeException('Heap type decoding');
			}
		}
		foreach([0,1]as$heap){
			$body="\0\x00\x1c\1\x64".chr($heap)."\x1a\x0b";
			file_put_contents("$dir/select.wasm",$header.$sec(1,"\1\x60\0\0").$sec(3,"\1\0").$sec(10,"\1".chr(strlen($body)).$body));
			$cmd=['type'=>$heap===0?'module':'assert_invalid','filename'=>'select.wasm','line'=>1];
			file_put_contents("$dir/test.json",json_encode(['commands'=>[$cmd]]));
			if(runSpec("$dir/test.json",$backend)!==['pass'=>1,'fail'=>0,'skip'=>0]){
				throw new RuntimeException('Typed select heap decoding');
			}
		}
		if(!trapMatches(new Wasm\TrapException('Null reference'),'null reference')||trapMatches(new Wasm\TrapException('Null function reference'),'null reference')||trapMatches(new RuntimeException('Null reference'),'null reference')){
			throw new RuntimeException('Null reference trap matching');
		}
	}
	echo"Specification runner self-test passed (intentional failures above)\n";
}finally{
	foreach(glob($dir.'/*')as$p){
		unlink($p);
	}rmdir($dir);
}
