<?php
declare(strict_types=1);
// WABT 1.0.42 omits data-count when a text module has no data segments,
// even if its instructions reference a data index. These exact fixtures
// need an explicit zero count to preserve the text module's invalidity.
// Never normalize user-supplied binaries or assert_malformed commands.
function normalizeWabtInvalidText(string$json,string$source):int{
	if(!in_array(basename($source),['memory_init.wast','memory_init64.wast'],true)){
		return 0;
	}
	$script=json_decode(file_get_contents($json),true,512,JSON_THROW_ON_ERROR);
	$lines=file($source);
	$fixed=0;
	$fixtures=[
		'47ebb6382fc1d9222cc6e9eed7c405d64f3e468998d058cf734c14c47b50a958'=>'(data.drop 0)',
		'edd265999b169d67f8e3556b9952c82aa3dc39d1a85c0098a1a98c05e4791d5e'=>'(memory.init 1 (i32.const 1234) (i32.const 1) (i32.const 1))',
		'da6427ead803a0677edd2758b0709776bc81c1eba3fcb5273dcc1a6c45c13850'=>'(memory.init 1 (i64.const 1234) (i32.const 1) (i32.const 1))',
	];
	foreach($script['commands']as$c){
		if($c['type']!=='assert_invalid'||($c['module_type']??'')!=='binary'){
			continue;
		}
		$path=dirname($json).'/'.basename($c['filename']);
		$bytes=file_get_contents($path);
		$needle=$fixtures[hash('sha256',$bytes)]??null;
		if($needle===null){
			continue;
		}
		$text=implode('',array_slice($lines,max(0,$c['line']-2),6));
		if(!str_contains($text,$needle)||!str_contains($text,'(assert_invalid')){
			continue;
		}
		if(ord($bytes[28])!==10){
			throw new LogicException('Unexpected fixture layout');
		}
		$patched=substr($bytes,0,28)."\x0c\x01\x00".substr($bytes,28);
		if(file_put_contents($path,$patched)!==strlen($patched)){
			throw new RuntimeException('Cannot normalize WABT fixture');
		}
		$fixed++;
	}
	return$fixed;
}
