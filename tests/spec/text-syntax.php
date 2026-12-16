<?php
declare(strict_types=1);
function elementTextDiagnostic(string$source):?string{
	if(!preg_match('//u',$source)){
		return'malformed UTF-8 encoding';
	}
	$tokens=[];
	$n=strlen($source);
	for($i=0;$i<$n;){
		if(str_contains(" \t\r\n",$source[$i])){
			$i++;
			continue;
		}
		$pair=substr($source,$i,2);
		if($pair===';;'){
			$end=strpos($source,"\n",$i);
			$i=$end===false?$n:$end+1;
			continue;
		}
		if($pair==='(;'){
			$depth=1;
			$i+=2;
			while($i<$n&&$depth){
				$p=substr($source,$i,2);
				if($p==='(;'){
					$depth++;
					$i+=2;
				}elseif($p===';)'){
					$depth--;
					$i+=2;
				}else{
					$i++;
				}
			}
			if($depth){
				return'unclosed comment';
			}
			continue;
		}
		$start=$i;
		$c=$source[$i++];
		if($c==='$'&&$i<$n&&$source[$i]==='"'){
			$i++;
			$contentStart=$i;
			while($i<$n){
				$ch=$source[$i++];
				if($ch==='"'){
					if($i===$contentStart+1){
						return'empty identifier';
					}
					break;
				}
				if(ord($ch)<32||ord($ch)===127){
					return'empty identifier';
				}
				if($ch==='\\'&&$i<$n){
					$i++;
				}
			}
			if($i<$n&&!str_contains(" \t\r\n()",$source[$i])&&!in_array(substr($source,$i,2),[';;','(;'],true)){
				return'unknown operator';
			}
			$tokens[]=substr($source,$start,$i-$start);
			continue;
		}
		if($c==='"'){
			while($i<$n){
				$c=$source[$i++];
				if($c==='\\'){
					if(substr($source,$i,2)==='u{'){
						$end=strpos($source,'}',$i+2);
						if($end===false){
							return'illegal escape';
						}
						$digits=substr($source,$i+2,$end-$i-2);
						if(!preg_match('/^[0-9a-fA-F](?:_?[0-9a-fA-F])*$/D',$digits)){
							return'illegal escape';
						}
						$value=hexdec(str_replace('_','',$digits));
						if($value>0x10ffff||($value>=0xd800&&$value<=0xdfff)){
							return'malformed UTF-8 codepoint';
						}
						$i=$end+1;
					}else{
						$i++;
					}
				}elseif($c==='"'){
					break;
				}elseif(ord($c)<32||ord($c)===127){
					return'illegal control character';
				}
			}
			if($i<$n&&!str_contains(" \t\r\n()",$source[$i])&&!in_array(substr($source,$i,2),[';;','(;'],true)){
				return'unknown operator';
			}
		}elseif($c!=='('&&$c!==')'){
			while($i<$n&&!str_contains(" \t\r\n",$source[$i])&&!str_contains('()"',$source[$i])&&substr($source,$i,2)!==';;'){
				$i++;
			}
		}
		if($c!=='"'&&$i<$n&&$source[$i]==='"'){
			return'unknown operator';
		}
		$token=substr($source,$start,$i-$start);
		if($token==='$'){
			return'empty identifier';
		}
		$tokens[]=$token;
	}
	foreach($tokens as$i=>$token){
		$shape=$tokens[$i+1]??'';
		$widths=['i8x16'=>16,'i16x8'=>8,'i32x4'=>4,'i64x2'=>2,'f32x4'=>4,'f64x2'=>2];
		if(($token==='v128.const'&&isset($widths[$shape]))||$token==='i8x16.shuffle'){
			$start=$i+($token==='v128.const'?2:1);
			$count=0;
			while(isset($tokens[$start+$count])&&preg_match('/^[+-]?(?:[0-9]|\.[0-9]|inf|nan)/',$tokens[$start+$count])){
				$count++;
			}
			$next=$tokens[$start+$count]??'';
			if($count!==($token==='v128.const'?$widths[$shape]:16)&&in_array($next,['(',')'],true)){
				return$token==='v128.const'?'wrong number of lane literals':'wrong number of lane indices';
			}
		}
		if(in_array($token,['i32.const','i64.const','f32.const','f64.const'],true)&&in_array($tokens[$i+1]??null,['nan:arithmetic','nan:canonical'],true)){
			return'unexpected token';
		}
		if(!in_array($token,['call','br','br_if','return_call','ref.func','local.get','local.set','local.tee','global.get','global.set'],true)){
			continue;
		}
		$literal=$tokens[$i+1]??'';
		if(!preg_match('/^(?:[0-9](?:_?[0-9])*|0x[0-9a-fA-F](?:_?[0-9a-fA-F])*)$/D',$literal)){
			continue;
		}
		$literal=str_replace('_','',$literal);
		$hex=str_starts_with($literal,'0x');
		$digits=ltrim($hex?substr($literal,2):$literal,'0');
		$max=$hex?'ffffffff':'4294967295';
		if(strlen($digits)>strlen($max)||(strlen($digits)===strlen($max)&&strcasecmp($digits,$max)>0)){
			return'i32 constant out of range';
		}
	}
	$stack=[[]];
	foreach($tokens as$t){
		if($t==='('){
			$stack[]=[];
		}elseif($t===')'){
			if(count($stack)<2){
				return null;
			}
			$node=array_pop($stack);
			$stack[count($stack)-1][]=$node;
		}else{
			$stack[count($stack)-1][]=$t;
		}
	}
	if(count($stack)!==1){
		return null;
	}
	$fields=$stack[0];
	if(count($fields)===1&&is_array($fields[0])&&($fields[0][0]??null)==='module'){
		$fields=array_slice($fields[0],1);
	}
	$definedTag=false;
	foreach($fields as$field){
		if(!is_array($field)){
			continue;
		}
		$kind=$field[0]??null;
		$inlineImport=false;
		if(in_array($kind,['func','table','memory','global','tag'],true)){
			foreach(array_slice($field,1)as$part){
				if(is_array($part)&&($part[0]??null)==='import'){
					$inlineImport=true;
					break;
				}
			}
		}
		if($definedTag&&($kind==='import'||$inlineImport)){
			return'import after tag';
		}
		if($kind==='tag'&&!$inlineImport){
			$definedTag=true;
		}
	}
	$dataNames=[];
	foreach($fields as$field){
		if(!is_array($field)||($field[0]??null)!=='data'){
			continue;
		}
		$name=$field[1]??null;
		if(!is_string($name)||!str_starts_with($name,'$')){
			continue;
		}
		if(isset($dataNames[$name])){
			return'duplicate data segment';
		}
		$dataNames[$name]=true;
	}
	$names=[];
	foreach($fields as$field){
		if(!is_array($field)||($field[0]??null)!=='elem'){
			continue;
		}
		$i=1;
		$name=$field[$i]??null;
		if(is_string($name)&&str_starts_with($name,'$')){
			if(isset($names[$name])){
				return'duplicate elem segment';
			}
			$names[$name]=true;
			$i++;
		}
		$head=$field[$i]??null;
		if($head==='declare'){
			$i++;
			if(!isset($field[$i])){
				return'unexpected token';
			}
		}elseif(is_array($head)&&($head[0]??null)==='table'){
			if(!isset($field[$i+2])){
				return'unexpected token';
			}
		}elseif($head===null){
			return'unexpected token';
		}
	}
	return null;
}
function annotationTextDiagnostic(string$source):?string{
	if(!preg_match('//u',$source)){
		return'malformed UTF-8 encoding';
	}
	if(!preg_match('/^\s*\(@/',$source,$m)){
		return null;
	}
	$i=strlen($m[0]);
	$n=strlen($source);
	$identifier=true;
	while($i<$n){
		$c=$source[$i++];
		if($c==='"'){
			$decoded='';
			$closed=false;
			while($i<$n){
				$ch=$source[$i++];
				if($ch==='"'){
					$closed=true;
					break;
				}
				if($identifier&&ord($ch)<32){
					return'empty annotation id';
				}
				if($ch==='\\'&&$i<$n){
					$hex=substr($source,$i,2);
					if(strlen($hex)===2&&preg_match('/^[0-9a-fA-F]{2}$/D',$hex)){
						$decoded.=chr(hexdec($hex));
						$i+=2;
						continue;
					}
					$decoded.=$source[$i++];
				}else{
					$decoded.=$ch;
				}
			}
			if(!$closed){
				return'unclosed string';
			}
			if($identifier&&!preg_match('//u',$decoded)){
				return'malformed UTF-8 encoding';
			}
		}
		$identifier=false;
		if($c===')'){
			break;
		}
	}
	return null;
}
