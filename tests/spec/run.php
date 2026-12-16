<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/autoload.php';
require __DIR__.'/text-syntax.php';
use Wasm\{Compiler,Module,GlobalValue,Memory,Table,F32Bits,DecodeException,ValidationException,LinkingException,TrapException,ResourceLimitException};
final class UnsupportedSpec extends RuntimeException{}
function bits(string$s):int{
	if(!preg_match('/^-?[0-9]+$/D',$s)){
		throw new UnsupportedSpec('Nondecimal bit pattern');
	}
	$negative=$s[0]==='-';
	$lo=0;
	$hi=0;
	foreach(str_split(ltrim($s,'-'))as$d){
		$v=$lo*10+(int)$d;
		$lo=$v&0xffffffff;
		$hi=($hi*10+($v>>32))&0xffffffff;
	}
	$v=($hi<<32)|$lo;
	return$negative?($v===PHP_INT_MIN?PHP_INT_MIN:(~$v)+1):$v;
}
function scalarBytes(string$type,string$v):string{
	return match($type){
		'i8'=>pack('C',bits($v)),'i16'=>pack('v',bits($v)),'i32','f32'=>pack('V',bits($v)),'i64','f64'=>pack('P',bits($v)),default=>throw new UnsupportedSpec('Unknown lane '.$type),
	};
}
function value(array$v,array&$refs):mixed{
	$t=$v['type'];
	$s=$v['value'];
	return match($t){
		'i32'=>(bits($s)<<32)>>32,'i64'=>bits($s),'f32'=>F32Bits::decode(scalarBytes($t,$s)),'f64'=>unpack('e',scalarBytes($t,$s))[1],
		'anyref'=>$s==='null'?null:new Wasm\ExternalAnyRef($refs[$s]??=new stdClass()),'externref'=>$s==='null'?null:($refs[$s]??=new stdClass()),'funcref'=>$s==='null'?-1:throw new UnsupportedSpec('Non-null function reference argument'),
		'v128'=>implode('',array_map(fn($x)=>scalarBytes($v['lane_type'],$x),$s)),default=>throw new UnsupportedSpec('Value type '.$t),
	};
}
function floatMatches(string$t,string$expected,string$actual):bool{
	if(!str_starts_with($expected,'nan:')){
		return scalarBytes($t,$expected)===$actual;
	}
	$b=unpack($t==='f32'?'V':'P',$actual)[1];
	$exp=$t==='f32'?0x7f800000:0x7ff0000000000000;
	$mant=$t==='f32'?0x7fffff:0xfffffffffffff;
	$quiet=$t==='f32'?0x400000:0x8000000000000;
	return($b&$exp)===$exp&&match($expected){
		'nan:canonical'=>($b&$mant)===$quiet,'nan:arithmetic'=>($b&$quiet)!==0,default=>throw new UnsupportedSpec('NaN pattern '.$expected),
	};
}
function matches(array$e,mixed$actual,array&$refs):bool{
	$t=$e['type'];
	$v=$e['value']??null;
	if($t==='either'){
		foreach($e['values']as$alternative){
			if(matches($alternative,$actual,$refs)){
				return true;
			}
		}
		return false;
	}
	if($t==='f32'||$t==='f64'){
		return is_float($actual)&&floatMatches($t,$v,$t==='f32'?F32Bits::encode($actual):pack('e',$actual));
	}
	if($t==='v128'){
		if(!is_string($actual)||strlen($actual)!==16){
			return false;
		}
		$lane=$e['lane_type'];
		$n=16/count($v);
		foreach($v as$i=>$x){
			$raw=substr($actual,(int)($i*$n),(int)$n);
			if(!(str_starts_with($lane,'f')?floatMatches($lane,$x,$raw):scalarBytes($lane,$x)===$raw)){
				return false;
			}
		}
		return true;
	}
	if($t==='anyref'&&$v!==null&&$v!=='null'){
		return$actual instanceof Wasm\ExternalAnyRef&&$actual->value===($refs[$v]??=new stdClass());
	}
	if($t==='externref'&&!array_key_exists('value',$e)){
		return is_object($actual)&&!($actual instanceof Wasm\ExternalAnyRef);
	}
	if($t==='refnull'&&!array_key_exists('value',$e)){
		return$actual===null||$actual===-1;
	}
	if($t==='nullfuncref'&&!array_key_exists('value',$e)){
		return$actual===-1;
	}
	if(in_array($t,['nullref','nullexnref','nullexternref'],true)&&!array_key_exists('value',$e)){
		return$actual===null;
	}
	if(in_array($t,['anyref','exnref'],true)&&$v==='null'){
		return$actual===null;
	}
	if(!array_key_exists('value',$e)){
		switch($t){
			case'funcref':return is_int($actual)&&$actual!==-1;
			case'arrayref':return$actual instanceof Wasm\ArrayRef;
			case'structref':return$actual instanceof Wasm\StructRef;
			case'i31ref':return$actual instanceof Wasm\I31Ref;
			case'eqref':return$actual instanceof Wasm\ArrayRef||$actual instanceof Wasm\StructRef||$actual instanceof Wasm\I31Ref;
		}
	}
	if($t==='funcref'&&$v==='0'){
		return is_int($actual)&&$actual!==-1;
	}
	if($t==='funcref'&&$v!=='null'){
		throw new UnsupportedSpec('Non-null function reference expectation');
	}
	return value($e,$refs)===$actual;
}
function trapMatches(Throwable$e,string$expected):bool{
	if(!$e instanceof TrapException){
		return false;
	}
	$m=strtolower($e->getMessage());
	if(preg_match('/^uninitialized element ([0-9]+)$/D',$expected,$parts)){
		return$m==='uninitialized element '.$parts[1];
	}
	return match($expected){
		'cast failure'=>$m==='reference cast failed','out of bounds array access'=>$m==='array bounds','null array reference'=>$m==='null array reference','null i31 reference'=>$m==='null i31 reference','null structure reference'=>$m==='null struct reference','null reference'=>$m==='null reference','null function reference'=>$e instanceof Wasm\TrapException&&$m==='null function reference','unreachable'=>$e instanceof Wasm\UnreachableException,'out of bounds memory access'=>$e instanceof Wasm\MemoryAccessException,'out of bounds table access','undefined element'=>$e instanceof Wasm\TableAccessException,'integer divide by zero'=>str_contains($m,'division by zero'),'integer overflow'=>str_contains($m,'overflow'),'invalid conversion to integer'=>str_contains($m,'invalid integer conversion'),'indirect call type mismatch'=>str_contains($m,'type mismatch'),'uninitialized element'=>str_contains($m,'uninitialized'),default=>throw new UnsupportedSpec('Trap expectation '.$expected),
	};
}
function assertMalformedText(string$path,string$expected,string$out):void{
	if(!is_file($path)){
		throw new RuntimeException('Missing text fixture');
	}
	$lexical=annotationTextDiagnostic(file_get_contents($path));
	if($lexical!==null){
		if($lexical!==$expected){
			throw new RuntimeException('Expected malformed text: '.$expected.'; got '.$lexical);
		}
		return;
	}
	$alternative=getenv('WASM_SPEC_WASM_TOOLS');
	if((in_array($expected,['duplicate field','illegal character','empty annotation id','unclosed annotation'],true)||($expected==='i32 constant out of range'&&preg_match('/\b(?:array\.new_fixed|struct\.get)\b/',file_get_contents($path))))&&$alternative!==false&&$alternative!==''){
		$lines=[];
		exec(escapeshellarg($alternative).' parse '.escapeshellarg($path).' -o '.escapeshellarg($out).' 2>&1',$lines,$status);
		$diagnostic=implode("\n",$lines);
		if($status!==1||!preg_match(match($expected){
			'duplicate field'=>'/^error: duplicate identifier: duplicate field named /m','i32 constant out of range'=>'/^error: invalid u32 number: constant out of range$/m','illegal character'=>'/^error: unexpected character /m','empty annotation id'=>'/^error: empty annotation id$/m','unclosed annotation'=>'/^error: unclosed annotation$/m',
		},$diagnostic)){
			throw new RuntimeException('Expected malformed text: '.$expected.'; got '.$diagnostic);
		}
		return;
	}
	$patterns=[
		'wrong number of lane literals'=>'/(?!) /',
		'wrong number of lane indices'=>'/(?!) /',
		'i8 constant out of range'=>'/lane index "(?:25[6-9]|2[6-9][0-9]|[3-9][0-9]{2}|[0-9]{4,})" out-of-range/i',
		'empty identifier'=>'/empty identifier/i',
		'unexpected token'=>'/unexpected token|Unexpected type at start of simd constant|invalid literal "[+-](?:0x[0-9a-f]+|[0-9]+)"/i',
		'unknown type'=>'/invalid func type index|undefined type|unknown type/i',
		'inline function type'=>'/expected [0-9]+ (arguments|results), got [0-9]+|^error: inline function type doesn\'t match type reference$/im',
		'duplicate func'=>'/redefinition of function/i',
		'duplicate global'=>'/redefinition of global/i',
		'duplicate table'=>'/redefinition of table/i',
		'multiple start sections'=>'/multiple start sections/i',
		'malformed UTF-8 codepoint'=>'/(?!) /',
		'illegal escape'=>'/(?!) /',
		'duplicate memory'=>'/redefinition of memory/i',
		'import after function'=>'/imports must occur before all non-import definitions/i',
		'import after global'=>'/imports must occur before all non-import definitions/i',
		'import after table'=>'/imports must occur before all non-import definitions/i',
		'import after memory'=>'/imports must occur before all non-import definitions/i',
		'import after tag'=>'/imports must occur before all non-import definitions/i',
		'duplicate elem segment'=>'/redefinition of elem(?:ent)?(?: segment)?/i',
		'duplicate data segment'=>'/redefinition of data(?: segment)?/i',
		'duplicate local'=>'/redefinition of (parameter|local)/i',
		'mismatching label'=>'/(?:unexpected|mismatching) label/i',
		'i32 constant out of range'=>'/invalid literal|integer out of range/i',
		'malformed UTF-8 encoding'=>'/invalid UTF-8|malformed UTF-8/i',
		'unclosed comment'=>'/EOF in block comment|unclosed comment/i',
		'constant out of range'=>'/invalid literal|^error: invalid (?:float value|i32 number|i64 number): constant out of range$/im',
		'unknown label'=>'/undefined label|unknown label/i',
		'illegal control character'=>'/(?!) /',
		'unclosed string'=>'/EOF in string|unterminated string|unclosed string/i',
		'unknown operator'=>'/unexpected token "@[^"\s()]+", expected a module field or a module|unexpected token "[^"\s()]+", expected (?:a numeric index or a name|a var)|unexpected token "[^"\s()]+", expected (?:a numeric literal|a Nat or Integer literal|a Float literal|an instr\.|an expr\.)|unexpected token (?:offset|align)=-[0-9]+, expected|unknown operator/i',
		'alignment must be a power of two'=>'/alignment must be (a )?power[- ]of[- ]two/i',
		'alignment'=>'/alignment must be (a )?power[- ]of[- ]two/i',
	];
	if(preg_match('/^unknown operator ([^\s]+)$/D',$expected,$operator)){
		$patterns[$expected]='/unexpected token "'.preg_quote($operator[1],'/').'", expected (?:an expr\.|an instr\.|i32, i64, f32, f64, v128, externref, exnref or funcref\.)/i';
	}
	if(!isset($patterns[$expected])){
		throw new UnsupportedSpec('Unmapped text diagnostic: '.$expected);
	}
	$supplement=elementTextDiagnostic(file_get_contents($path));
	if($supplement!==null){
		if($supplement!==$expected){
			throw new RuntimeException('Expected malformed text: '.$expected.'; got '.$supplement);
		}
		return;
	}
	$lines=[];
	exec(($alternative&&!getenv('WASM_SPEC_WAT2WASM')?escapeshellarg($alternative).' parse ':escapeshellarg(getenv('WASM_SPEC_WAT2WASM')?:'wat2wasm').' --enable-all --no-check ').escapeshellarg($path).' -o '.escapeshellarg($out).' 2>&1',$lines,$status);
	$diagnostic=implode("\n",$lines);
	$compatible=false;
	if($alternative&&!getenv('WASM_SPEC_WAT2WASM')&&$status===1){
		$source=file_get_contents($path);
		$header=strtok($diagnostic,"\n")?:"";
		$compatible=match($expected){
			'duplicate func','duplicate global','duplicate table','duplicate memory','duplicate local'=>$header==='error: '.$expected.' identifier',
			'import after function','import after global','import after table','import after memory','import after tag'=>$header==='error: '.$expected,
			'constant out of range'=>preg_match('/^error: invalid i(?:8|16) number: constant out of range$/D',$header)===1,
			'unknown operator'=>preg_match('/^error: (?:expected a (?:float|i8|i16|i32|i64)|unexpected token, expected an index or an identifier|expected valid module field)$/D',$header)===1||($header==='error: u64 constant out of range'&&preg_match('/\b(?:offset|align)=-[0-9]/',$source)),
			'unexpected token'=>preg_match('/^error: (?:expected a (?:lane index|u8|float|i32|i64)|expected `[()]`|extra tokens remaining after parse|invalid u8 number: constant out of range|operators remaining after end of function body or expression \(at offset 0x[0-9a-f]+\)|`(?:else|catch|catch_all)` found outside `(?:If|LegacyTry)` block \(at offset 0x[0-9a-f]+\))$/D',$header)===1,
			'i8 constant out of range'=>$header==='error: invalid u8 number: constant out of range'||($header==='error: malformed lane index'&&preg_match('/\b(?:extract_lane(?:_[su])?|replace_lane|load[0-9]+_lane|store[0-9]+_lane)\s+(?:25[6-9]|2[6-9][0-9]|[3-9][0-9]{2}|[0-9]{4,})\b/',$source)),
			'multiple start sections'=>preg_match('/^error: section out of order \(at offset 0x[0-9a-f]+\)$/D',$header)&&preg_match_all('/\(start\s/',$source)>1,
			default=>isset($operator[1])&&preg_match('/^error: (?:unknown operator or unexpected token|unexpected token, expected one of: .+)$/D',$header)&&preg_match('/(?<=[\s(])'.preg_quote($operator[1],'/').'(?=[\s)])/',$source),
		};
	}
	if($status!==1||!preg_match('/error:/i',$diagnostic)||(!preg_match($patterns[$expected],$diagnostic)&&!$compatible)){
		throw new RuntimeException('Expected malformed text: '.$expected.'; got '.$diagnostic);
	}
}
function runSpec(string$json,string$backend="aot"):array{
	if(!in_array($backend,["aot","interpreter"],true)){
		throw new InvalidArgumentException("Unknown backend: ".$backend);
	}
	$doc=json_decode(file_get_contents($json),true,512,JSON_THROW_ON_ERROR);
	$dir=sys_get_temp_dir().'/wasm-spec-'.bin2hex(random_bytes(8));
	mkdir($dir,0700);
	$imports=['spectest'=>['global_i32'=>new GlobalValue(666,false,0x7f),'global_i64'=>new GlobalValue(666,false,0x7e),'global_f32'=>new GlobalValue(666.6,false,0x7d),'global_f64'=>new GlobalValue(666.6,false,0x7c),'table'=>new Table(10,20),'table64'=>new Table(10,20,0x70,null,true),'memory'=>new Memory(1,2)]];
	foreach(['print','print_i32','print_i64','print_f32','print_f64','print_i32_f32','print_f64_f64']as$name){
		$imports['spectest'][$name]=static fn(...$args)=>null;
	}
	$runtimeConfig=new Wasm\RuntimeConfig(max_memory_pages:1024);
	$compilerConfig=new Wasm\CompilerConfig(max_input_bytes:1048576,max_decoded_instructions:1000000,max_structural_work:10000000,max_block_depth:1024,max_function_locals:10000,max_module_locals:100000,max_output_bytes:134217728,max_vector_length:20000);
	$current=null;
	$named=[];
	$definitions=[];
	$refs=[];
	$counts=['pass'=>0,'fail'=>0,'skip'=>0];
	$compile=function(array$c,int$i)use($json,$dir,$compilerConfig,$backend){
		$path=dirname($json).'/'.$c['filename'];
		if(!is_file($path)){
			throw new RuntimeException('Missing module '.$path);
		}
		if(($c['module_type']??'binary')!=='binary'){
			if(($c['module_type']??'')!=='text'||!in_array($c['type'],['assert_invalid','module'],true)){
				throw new UnsupportedSpec('Text module outside binary compiler scope');
			}
			$binary="$dir/$i.wasm";
			$lines=[];
			exec((getenv('WASM_SPEC_WASM_TOOLS')&&($c['type']==='module'||!getenv('WASM_SPEC_WAT2WASM'))?escapeshellarg(getenv('WASM_SPEC_WASM_TOOLS')).' parse ':escapeshellarg(getenv('WASM_SPEC_WAT2WASM')?:'wat2wasm').' --enable-all --no-check ').escapeshellarg($path).' -o '.escapeshellarg($binary).' 2>&1',$lines,$status);
			if($status!==0||!is_file($binary)){
				throw new RuntimeException('Invalid text conversion failed: '.implode("\n",$lines));
			}
			$path=$binary;
		}
		if($backend==='interpreter'){
			$bytes=file_get_contents($path,false,null,0,$compilerConfig->max_input_bytes+1);
			if($bytes===false){
				throw new RuntimeException('Cannot read module');
			}
			$frontend=new Wasm\Compiler\Frontend($bytes,$compilerConfig);
			return static fn(array$imports=[],?Wasm\ExecutionBudget$start_budget=null,?Wasm\RuntimeConfig$runtime_config=null):Module=>$frontend->instantiate_interpreted($imports,$start_budget,$runtime_config);
		}
		$out="$dir/$i.php";
		(new Compiler($compilerConfig))->transpile($path,$out);
		return require$out;
	};
	$action=function(array$a)use(&$current,&$named,&$refs){
		$m=isset($a['module'])?($named[$a['module']]??null):$current;
		if(!$m instanceof Module){
			throw new RuntimeException('No instantiated target module');
		}
		return match($a['type']){
			'invoke'=>$m->invoke($a['field'],array_map(function($v)use(&$refs){
				return value($v,$refs);
			},$a['args']??[])),'get'=>$m->get_global($a['field']),default=>throw new UnsupportedSpec('Action '.$a['type']),
		};
	};
	try{
		foreach($doc['commands']as$i=>$c){
			$status='pass';
			$detail='';
			try{
				switch($c['type']){
					case'module_definition':$definitions[$c['name']??'']=$compile($c,$i);
						break;
					case'module':if(($c['definition']??false)===true||($c['definition']??false)==='true'){
						$definitions[$c['name']??'']=$compile($c,$i);
						break;
					}
						$current=null;
						if(isset($c['name'])){
							unset($named[$c['name']]);
						}
						$current=$compile($c,$i)($imports,runtime_config:$runtimeConfig);
						if(isset($c['name'])){
							$named[$c['name']]=$current;
						}
						break;
					case'module_instance':case'instance':$current=null;
						unset($named[$c['instance']]);
						$factory=$definitions[$c['definition']??$c['module']]??throw new RuntimeException('Unknown module definition');
						$current=$factory($imports,runtime_config:$runtimeConfig);
						$named[$c['instance']]=$current;
						break;
					case'register':$m=isset($c['name'])?($named[$c['name']]??null):$current;
						if(!$m instanceof Module){
							throw new RuntimeException('No module to register');
						}
						$imports[$c['as']]=$m->link_exports();
						break;
					case'action':$action($c['action']);
						break;
					case'assert_return':$actual=$action($c['action']);
						if(isset($c['either'])){
							$ok=false;
							foreach($c['either']as$alternative){
								if(matches($alternative,$actual,$refs)){
									$ok=true;
									break;
								}
							}
							if(!$ok){
								throw new RuntimeException('No permitted result matched');
							}
							break;
						}
						$expected=$c['expected'];
						$values=count($expected)===0?($actual===null?[]:[$actual]):(count($expected)===1?[$actual]:$actual);
						if(!is_array($values)||count($values)!==count($expected)){
							throw new RuntimeException('Result arity mismatch');
						}
						foreach($expected as$j=>$e){
							if(!matches($e,$values[$j],$refs)){
								throw new RuntimeException('Result mismatch at index '.$j.' expected '.json_encode($e).' actual '.(is_string($values[$j])?bin2hex($values[$j]):var_export($values[$j],true)));
							}
						}
						break;
					case'assert_malformed':case'assert_invalid':if($c['type']==='assert_malformed'&&($c['module_type']??'binary')==='text'){
						assertMalformedText(dirname($json).'/'.$c['filename'],$c['text'],"$dir/$i.wasm");
						break;
					}
						$caught=null;
						try{
							$compile($c,$i);
						}catch(DecodeException|ValidationException$e){
							$caught=$e;
						}
						if(!($c['type']==='assert_malformed'?$caught instanceof DecodeException:$caught instanceof ValidationException)){
							throw new RuntimeException('Expected '.$c['type'].'; got '.($caught?get_class($caught):'successful compilation'));
						}
						if($c['type']==='assert_invalid'&&($c['module_type']??'binary')==='text'&&!str_contains(strtolower($caught->getMessage()),strtolower($c['text']))){
							throw new RuntimeException('Expected invalid text diagnostic: '.$c['text'].'; got '.$caught->getMessage());
						}
						break;
					case'assert_unlinkable':$factory=$compile($c,$i);
						try{
							$factory($imports,runtime_config:$runtimeConfig);
						}catch(LinkingException){
							break;
						}
						throw new RuntimeException('Expected linking failure');
					case'assert_uninstantiable':$factory=$compile($c,$i);
						try{
							$factory($imports,runtime_config:$runtimeConfig);
						}catch(TrapException$e){
							if(trapMatches($e,$c['text'])){
								break;
							}
							throw$e;
						}
						throw new RuntimeException('Expected instantiation trap');
					case'assert_exception':try{
						$action($c['action']);
					}catch(Wasm\ThrownException){
						break;
					}
						throw new RuntimeException('Expected WebAssembly exception');
					case'assert_trap':try{
						$action($c['action']);
					}catch(TrapException$e){
						if(trapMatches($e,$c['text'])){
							break;
						}
						throw$e;
					}
						throw new RuntimeException('Expected trap');
					case'assert_exhaustion':try{
						$action($c['action']);
					}catch(ResourceLimitException$e){
						if($c['text']==='call stack exhausted'&&$e->getMessage()==='Call limit'){
							break;
						}
						throw$e;
					}
						throw new RuntimeException('Expected exhaustion');
					default:throw new UnsupportedSpec('Command '.$c['type']);
				}
			}catch(UnsupportedSpec$e){
				$status='skip';
				$detail=$e->getMessage();
			}catch(Throwable$e){
				$status='fail';
				$detail=get_class($e).': '.$e->getMessage();
				if(in_array($e->getMessage(),['No instantiated target module','No module to register'],true)){
					$detail='[dependent failure] '.$detail;
				}
			}
			$counts[$status]++;
			if($status!=='pass'){
				echo basename($json).':'.$c['line'].' '.$status.' '.$c['type'].' '.$detail."\n";
			}
		}
	}finally{
		foreach(glob($dir.'/*')as$p){
			unlink($p);
		}rmdir($dir);
	}
	return$counts;
}
if(realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__){
	$backend='aot';
	$paths=[];
	foreach(array_slice($argv,1)as$arg){
		if(str_starts_with($arg,'--backend=')){
			$backend=substr($arg,10);
		}else{
			$paths[]=$arg;
		}
	}
	if(count($paths)!==1||!is_file($paths[0])||!in_array($backend,['aot','interpreter','both'],true)){
		fwrite(STDERR,"Usage: php tests/spec/run.php [--backend=aot|interpreter|both] suite.json\n");
		exit(2);
	}
	$total=['pass'=>0,'fail'=>0,'skip'=>0];
	$bad=false;
	try{
		foreach($backend==='both'?['aot','interpreter']:[$backend]as$mode){
			if($backend==='both'){
				echo"=== $mode ===\n";
			}
			$counts=runSpec($paths[0],$mode);
			foreach($total as$k=>$v){
				$total[$k]+=$counts[$k];
			}
			$bad=$bad||$counts['fail']||$counts['skip']||!$counts['pass'];
			if($backend==='both'){
				echo$mode.' '.json_encode($counts)."\n";
			}
		}
	}catch(Throwable$e){
		fwrite(STDERR,$e->getMessage()."\n");
		exit(2);
	}
	echo json_encode($total)."\n";
	exit($bad?1:0);
}
