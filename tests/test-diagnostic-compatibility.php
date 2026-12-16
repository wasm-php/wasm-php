<?php
declare(strict_types=1);
require __DIR__.'/spec/run.php';
$dir=sys_get_temp_dir().'/wasm-diagnostic-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$old=[];
foreach(['WASM_SPEC_WASM_TOOLS','WASM_SPEC_WAT2WASM','DIAG_STATUS','DIAG_TEXT']as$key){
	$old[$key]=getenv($key);
}
$count=0;
try{
	$tool="$dir/converter";
	file_put_contents($tool,'#!/bin/sh'."\n".'printf "%s\\n" "$DIAG_TEXT" >&2'."\n".'exit "$DIAG_STATUS"'."\n");
	chmod($tool,0700);
	putenv('WASM_SPEC_WASM_TOOLS='.$tool);
	putenv('WASM_SPEC_WAT2WASM');
	$check=function(string$expected,string$diagnostic,int$status,bool$pass,string$source='(module)')use($dir,&$count):void{
		file_put_contents("$dir/input.wat",$source);
		putenv('DIAG_STATUS='.$status);
		putenv('DIAG_TEXT='.$diagnostic);
		$accepted=true;
		try{
			assertMalformedText("$dir/input.wat",$expected,"$dir/out.wasm");
		}catch(RuntimeException$e){
			$accepted=false;
		}
		if($accepted!==$pass){
			throw new RuntimeException("Unexpected acceptance=$accepted for $expected / $status / $diagnostic / $source");
		}
		$count++;
	};
	$rows=[];
	foreach(['func','global','table','memory','local']as$kind){
		$rows[]=['duplicate '.$kind,'error: duplicate '.$kind.' identifier'];
	}
	foreach(['function','global','table','memory','tag']as$kind){
		$rows[]=['import after '.$kind,'error: import after '.$kind];
	}
	foreach(['8','16','32','64']as$width){
		$rows[]=['constant out of range','error: invalid i'.$width.' number: constant out of range'];
	}
	$rows[]=['constant out of range','error: invalid float value: constant out of range'];
	foreach(['float','i8','i16','i32','i64']as$kind){
		$rows[]=['unknown operator','error: expected a '.$kind];
	}
	foreach(['unexpected token, expected an index or an identifier','expected valid module field']as$message){
		$rows[]=['unknown operator','error: '.$message];
	}
	foreach(['lane index','u8','float','i32','i64']as$kind){
		$rows[]=['unexpected token','error: expected a '.$kind];
	}
	foreach(['expected `(`','expected `)`','extra tokens remaining after parse','invalid u8 number: constant out of range','operators remaining after end of function body or expression (at offset 0x12)','`else` found outside `If` block (at offset 0x12)','`catch` found outside `LegacyTry` block (at offset 0x12)','`catch_all` found outside `LegacyTry` block (at offset 0x12)']as$message){
		$rows[]=['unexpected token','error: '.$message];
	}
	array_push($rows,['i8 constant out of range','error: invalid u8 number: constant out of range'],['inline function type',"error: inline function type doesn't match type reference"],['duplicate field','error: duplicate identifier: duplicate field named x'],['illegal character','error: unexpected character !'],['empty annotation id','error: empty annotation id'],['unclosed annotation','error: unclosed annotation']);
	foreach($rows as[$expected,$message]){
		$check($expected,$message,1,true);
		foreach([0,2,127]as$status){
			$check($expected,$message,$status,false);
		}
		$check($expected,'',1,false);
		$check($expected,'error: unrelated parser failure',1,false);
	}
	foreach([
		['unknown operator','error: u64 constant out of range','(module (func i32.load offset=-1))','(module)'],
		['i8 constant out of range','error: malformed lane index','(module (func i8x16.extract_lane_s 256))','(module (func i8x16.extract_lane_s 255))'],
		['multiple start sections','error: section out of order (at offset 0x12)','(module (start 0) (start 1))','(module (start 0))'],
		['unknown operator anyfunc','error: unknown operator or unexpected token','(module (table 1 anyfunc))','(module (table 1 funcref))'],
		['unknown operator anyfunc','error: unexpected token, expected one of: funcref','(module (table 1 anyfunc))','(module (table 1 funcref))'],
		['i32 constant out of range','error: invalid u32 number: constant out of range','(module (func array.new_fixed 0 4294967296))','(module)'],
	]as[$expected,$message,$source,$other]){
		$check($expected,$message,1,true,$source);
		$check($expected,$message,0,false,$source);
		$check($expected,$message,1,false,$other);
		$check($expected,'error: unrelated parser failure',1,false,$source);
	}
	foreach([
		['(module (tag) (import "" "" (func)))','import after tag'],
		['(module (func (call 4294967296)))','i32 constant out of range'],
		['(module (func (v128.const i32x4 1 2 3)))','wrong number of lane literals'],
		['(module (func (i8x16.shuffle 0 1)))','wrong number of lane indices'],
		['(module (func $))','empty identifier'],
		['(module (data "\\u{110000}"))','malformed UTF-8 codepoint'],
		['(module (data "\\u{_1}"))','illegal escape'],
		['(; unclosed','unclosed comment'],
		['(module (data $d "a") (data $d "b"))','duplicate data segment'],
		['(module (elem $e func) (elem $e func))','duplicate elem segment'],
		['(module (func f32.const nan:canonical))','unexpected token'],
		["(module (data \"a\x01b\"))",'illegal control character'],
		[";;\xff\n(module)",'malformed UTF-8 encoding'],
		['(@foo "unclosed','unclosed string'],
	]as[$source,$expected]){
		$check($expected,'',0,true,$source);
		$check('duplicate memory','error: duplicate memory identifier',1,false,$source);
	}
	echo"Diagnostic compatibility regression passed ($count cases)\n";
}finally{
	foreach($old as$key=>$value){
		putenv($value===false?$key:$key.'='.$value);
	}
	foreach(glob("$dir/*")as$file){
		unlink($file);
	}rmdir($dir);
}
