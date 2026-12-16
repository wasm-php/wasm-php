<?php
declare(strict_types=1);
namespace Wasm\Compiler;
require_once __DIR__.'/shared.php';
use ArrayAccess;
use Countable;
use IteratorAggregate;
use Traversable;
use ArrayIterator;
use Throwable;
use LogicException;
use InvalidArgumentException;
final class Emitter{
	use Numeric;
	use Simd;
	use ReferenceSubtyping;
	public function __construct(private array$type_metadata=[]){}
	private static function tick(int&$fuel,?\Wasm\Compiler\ExecutionBudget$execution_budget):void{
		$execution_budget?->checkpoint();
		if(--$fuel<0){
			throw new \Wasm\Compiler\ResourceLimitException("Fuel exhausted");
		}
	}
	// Compiler input is bounded to 1 MiB and one million decoded instructions.
	private static function compiler_location(int$op,int$index,int$offset):string{
		if($op<0||$op>255||$index<0||$index>0xffffff||$offset<0||$offset>0xffffff){
			throw new LogicException('Instruction location overflow');
		}
		return'$location='.(($op<<48)|($index<<24)|$offset).';';
	}
	private static function compiler_trap_location():string{
		return'$e->record_wasm_instruction($location>>48,($location>>24)&0xffffff,$depth,$location&0xffffff);';
	}
	// Materialize only values crossing a safe instruction run boundary.
	private function compile_stack_run(array$run,array$checkpoints=[]):string{
		$stack=[];
		$code='';
		$id=0;
		$pure=[];
		$expressions=[];
		$local_versions=[];
		$local_values=[];
		$local_writes=[];
		$vector_constants=[];
		$removed=[];
		// Integers represent known constants; strings represent generated variables.
		$pop=function()use(&$stack,&$code,&$id):int|string{
			if($stack){
				return array_pop($stack);
			}
			$v='$sv'.(++$id);
			$code.=$v.'=self::pop($s);';
			return$v;
		};
		foreach($run as$ri=>[$op,$a]){
			$code.=$checkpoints[$ri]??'';
			if($op===1){
				continue;
			}
			// Only validated, non-trapping vector operations enter this run.
			if($op===0xfd){
				$literal=function(string$raw)use(&$vector_constants):string{
					$expr="hex2bin('".bin2hex($raw)."')";
					$vector_constants[$expr]=$raw;
					return$expr;
				};
				if(is_string($a)){
					$stack[]=$literal($a);
					continue;
				}
				$sub=$a[0];
				if(($info=self::simd_integer_info($sub))!==null){
					$unary=in_array($info[1],['abs','neg','popcnt'],true);
					$shift=in_array($info[1],['shl','shr_s','shr_u'],true);
					$y=$pop();
					$x=$unary?$y:$pop();
					if(isset($vector_constants[$x])&&($unary||($shift?is_int($y):isset($vector_constants[$y])))){
						$args=[$vector_constants[$x]];
						if(!$unary){
							$args[]=$shift?$y:$vector_constants[$y];
						}
						self::simd_integer($info,$args);
						$stack[]=$literal($args[0]);
						continue;
					}
					$expr='self::compiled_simd_integer('.$sub.','.$x.($unary?'':','.$y).')';
					if(isset($expressions[$expr])){
						$stack[]=$expressions[$expr];
						continue;
					}
					$v='$sv'.(++$id);
					$expressions[$expr]=$v;
					$pure[$v]=[$expr,strlen($code)];
					$code.=$v.'='.$expr.';';
					$stack[]=$v;
					continue;
				}
				$y=$pop();
				$x=$sub===77?$y:$pop();
				if(isset($vector_constants[$x],$vector_constants[$y])){
					$u=$vector_constants[$x];
					$w=$vector_constants[$y];
					$stack[]=$literal(match($sub){
						77=>~$u,78=>$u&$w,79=>$u&~$w,80=>$u|$w,81=>$u^$w,
					});
					continue;
				}
				$expr=match($sub){
					77=>'~('.$x.')',78=>'('.$x.')&('.$y.')',79=>'('.$x.')&~('.$y.')',80=>'('.$x.')|('.$y.')',81=>'('.$x.')^('.$y.')',
				};
				if(isset($expressions[$expr])){
					$stack[]=$expressions[$expr];
					continue;
				}
				$v='$sv'.(++$id);
				$expressions[$expr]=$v;
				$pure[$v]=[$expr,strlen($code)];
				$code.=$v.'='.$expr.';';
				$stack[]=$v;
				continue;
			}
			if($op===0x1a){
				$pop();
				continue;
			}
			if($op===0x21||$op===0x22){
				$v=$pop();
				if(isset($local_writes[$a])){
					$removed[$local_writes[$a][0]]=[$local_writes[$a][1],true];
				}
				$assignment='$l['.(int)$a.']='.$v.';';
				$local_writes[$a]=[strlen($code),strlen($assignment)];
				$code.=$assignment;
				$local_versions[$a]=($local_versions[$a]??0)+1;
				$local_values[$a]=$v;
				if($op===0x22){
					$stack[]=$v;
				}
				continue;
			}
			if(($op===0x41||$op===0x42)&&is_int($a)){
				$stack[]=$a===PHP_INT_MIN?'PHP_INT_MIN':$a;
				continue;
			}
			if($op===0x20&&array_key_exists($a,$local_values)){
				$stack[]=$local_values[$a];
				continue;
			}
			$v='$sv'.(++$id);
			if($op>=0x41&&$op<=0x44){
				$expr=(is_float($a)?F32Bits::literal($a):($a===PHP_INT_MIN?'PHP_INT_MIN':var_export($a,true)));
			}elseif($op===0x20){
				$expr='$l['.(int)$a.']';
			}elseif($op===0x45||$op===0x50){
				$x=$pop();
				if(is_int($x)){
					$stack[]=(int)($x===0);
					continue;
				}
				$expr='(int)('.$x.'===0)';
			}elseif(in_array($op,[0x67,0x68,0x69,0x79,0x7a,0x7b],true)){
				$x=$pop();
				$bits=$op>=0x79?64:32;
				$helper=match($op){
					0x67,0x79=>'count_leading_bits',0x68,0x7a=>'count_trailing_bits',default=>'count_set_bits',
				};
				if(is_int($x)){
					$stack[]=self::$helper($x,$bits);
					continue;
				}
				$expr='self::'.$helper.'('.$x.','.$bits.')';
			}elseif(in_array($op,[0xa7,0xac,0xad,0xc0,0xc1,0xc2,0xc3,0xc4],true)){
				$x=$pop();
				if(is_int($x)){
					$fold=self::numeric($op,$x,$x);
					$stack[]=$fold===PHP_INT_MIN?'PHP_INT_MIN':$fold;
					continue;
				}
				$expr=match($op){
					0xa7=>'self::i32('.$x.')',
					0xac=>'('.$x.')',
					0xad=>'('.$x.')&0xffffffff',
					0xc0,0xc2=>'((('.$x.')<<56)>>56)',
					0xc1,0xc3=>'((('.$x.')<<48)>>48)',
					0xc4=>'((('.$x.')<<32)>>32)',
				};
			}else{
				$y=$pop();
				$x=$pop();
				if(is_int($x)&&is_int($y)&&in_array($op,[0x46,0x47,0x48,0x49,0x4a,0x4b,0x4c,0x4d,0x4e,0x4f,0x51,0x52,0x53,0x54,0x55,0x56,0x57,0x58,0x59,0x5a,0x6a,0x6b,0x6c,0x71,0x72,0x73,0x74,0x75,0x76,0x77,0x78,0x7c,0x7d,0x7e,0x83,0x84,0x85,0x86,0x87,0x88,0x89,0x8a],true)){
					$fold=self::numeric($op,$x,$y);
					$stack[]=$fold===PHP_INT_MIN?'PHP_INT_MIN':$fold;
					continue;
				}
				// Operands have already been evaluated; retain their side effects and fuel.
				if(($op===0x6a||$op===0x6b)&&$y===0){
					$stack[]=$x;
					continue;
				}
				if($op===0x6a&&$x===0){
					$stack[]=$y;
					continue;
				}
				if($op===0x6c){
					if($x===0||$y===0){
						$stack[]=0;
						continue;
					}
					if($x===1){
						$stack[]=$y;
						continue;
					}
					if($y===1){
						$stack[]=$x;
						continue;
					}
					// A signed i32 constant can represent the high bit (2^31).
					$c=is_int($x)?$x:(is_int($y)?$y:null);
					if($c!==null){
						$bits=$c&0xffffffff;
						if($bits!==0&&($bits&($bits-1))===0){
							$shift=0;
							while($bits>1){
								$bits>>=1;
								++$shift;
							}
							$operand=is_int($x)?$y:$x;
							$expr='self::i32(('.$operand.')<<'.$shift.')';
							if(isset($expressions[$expr])){
								$stack[]=$expressions[$expr];
								continue;
							}
							$expressions[$expr]=$v;
							$pure[$v]=[$expr,strlen($code)];
							$code.=$v.'='.$expr.';';
							$stack[]=$v;
							continue;
						}
					}
				}
				$expr=match($op){
					0x46=>'(int)(('.$x.')===('.$y.'))',
					0x47=>'(int)(('.$x.')!==('.$y.'))',
					0x48=>'(int)(('.$x.')<('.$y.'))',
					0x49=>'(int)((('.$x.')&0xffffffff)<(('.$y.')&0xffffffff))',
					0x4a=>'(int)(('.$x.')>('.$y.'))',
					0x4b=>'(int)((('.$x.')&0xffffffff)>(('.$y.')&0xffffffff))',
					0x4c=>'(int)(('.$x.')<=('.$y.'))',
					0x4d=>'(int)((('.$x.')&0xffffffff)<=(('.$y.')&0xffffffff))',
					0x4e=>'(int)(('.$x.')>=('.$y.'))',
					0x4f=>'(int)((('.$x.')&0xffffffff)>=(('.$y.')&0xffffffff))',
					0x51=>'(int)(('.$x.')===('.$y.'))',
					0x52=>'(int)(('.$x.')!==('.$y.'))',
					0x53=>'(int)(('.$x.')<('.$y.'))',
					0x54=>'(int)((('.$x.')^PHP_INT_MIN)<(('.$y.')^PHP_INT_MIN))',
					0x55=>'(int)(('.$x.')>('.$y.'))',
					0x56=>'(int)((('.$x.')^PHP_INT_MIN)>(('.$y.')^PHP_INT_MIN))',
					0x57=>'(int)(('.$x.')<=('.$y.'))',
					0x58=>'(int)((('.$x.')^PHP_INT_MIN)<=(('.$y.')^PHP_INT_MIN))',
					0x59=>'(int)(('.$x.')>=('.$y.'))',
					0x5a=>'(int)((('.$x.')^PHP_INT_MIN)>=(('.$y.')^PHP_INT_MIN))',
					0x6a=>'self::i32(('.$x.')+('.$y.'))',
					0x6b=>'self::i32(('.$x.')-('.$y.'))',
					0x6c=>'self::i32(('.$x.')*('.$y.'))',
					0x71=>'('.$x.')&('.$y.')',
					0x72=>'('.$x.')|('.$y.')',
					0x73=>'('.$x.')^('.$y.')',
					0x74=>'self::i32(('.$x.')<<(('.$y.')&31))',
					0x75=>'('.$x.')>>(('.$y.')&31)',
					0x76=>'self::i32((('.$x.')&0xffffffff)>>(('.$y.')&31))',
					0x77=>'self::i32((( '.$x.')<<(('.$y.')&31))|((('.$x.')&0xffffffff)>>((-('.$y.'))&31)))',
					0x78=>'self::i32(((('.$x.')&0xffffffff)>>(('.$y.')&31))|(('.$x.')<<((-('.$y.'))&31)))',
					0x7c=>'self::add64('.$x.','.$y.')',
					0x7d=>'self::sub64('.$x.','.$y.')',
					0x7e=>'self::mul64('.$x.','.$y.')',
					0x83=>'('.$x.')&('.$y.')',
					0x84=>'('.$x.')|('.$y.')',
					0x85=>'('.$x.')^('.$y.')',
					0x86=>'('.$x.')<<(('.$y.')&63)',
					0x87=>'('.$x.')>>(('.$y.')&63)',
					0x88=>'((('.$y.')&63)===0?('.$x.'):(((('.$x.')>>1)&PHP_INT_MAX)>>((('.$y.')&63)-1)))',
					0x89=>'((('.$y.')&63)===0?('.$x.'):((('.$x.')<<(('.$y.')&63))|(((('.$x.')>>1)&PHP_INT_MAX)>>(63-(('.$y.')&63)))))',
					0x8a=>'((('.$y.')&63)===0?('.$x.'):((((( '.$x.')>>1)&PHP_INT_MAX)>>((('.$y.')&63)-1))|(('.$x.')<<(64-(('.$y.')&63)))))',
					default=>'self::numeric('.$op.','.$x.','.$y.')',
				};
			}
			$key=$op===0x20?$expr.'@'.($local_versions[$a]??0):$expr;
			if(isset($expressions[$key])){
				$stack[]=$expressions[$key];
				continue;
			}
			$expressions[$key]=$v;
			$pure[$v]=[$expr,strlen($code)];
			$code.=$v.'='.$expr.';';
			$stack[]=$v;
		}
		foreach($stack as$v){
			$code.='$s[]='.$v.';';
		}
		// Count uses once, excluding overwritten local assignments. Pure definitions
		// are visited backwards so removing a definition releases its operands.
		$uses=[];
		$scan=function(string$text,int$delta)use(&$uses):void{
			preg_match_all('/\$sv[0-9]+/',$text,$matches);
			foreach($matches[0]as$v){
				$uses[$v]=($uses[$v]??0)+$delta;
			}
		};
		if($pure){
			$scan($code,1);
			foreach($removed as$at=>[$length]){
				$scan(substr($code,$at,$length),-1);
			}
			foreach(array_reverse($pure,true)as$v=>[$expr,$at]){
				if(($uses[$v]??0)!==1){
					continue;
				}
				$removed[$at]=[strlen($v)+strlen($expr)+2,false];
				$scan($expr,-1);
			}
		}
		if($removed){
			ksort($removed,SORT_NUMERIC);
			$parts=[];
			$pos=0;
			foreach($removed as$at=>[$length,$pad]){
				$parts[]=substr($code,$pos,$at-$pos);
				if($pad){
					$parts[]=str_repeat(' ',$length);
				}
				$pos=$at+$length;
			}
			$parts[]=substr($code,$pos);
			$code=implode('',$parts);
		}
		return$code;
	}
	// Compile structured control into PHP labels, preserving WASM stack and fuel rules.
	public function compile_control(array$ops,int$q,string$positions):?string{
		$id=0;
		$tick='self::tick($fuel,$execution_budget);';
		$emit=function(array$ops,array$labels,string$positions)use(&$emit,&$id,$tick):?string{
			$code='';
			$checked='';
			$count=0;
			$run=[];
			$checkpoints=[];
			$flush=function()use(&$code,&$checked,&$count,&$run,&$checkpoints):void{
				if(!$count){
					return;
				}
				// Validated adjacent local reads/writes need no operand array round trip.
				// Keep both instruction checkpoints and their diagnostic locations.
				$checked=preg_replace_callback('~\$s\[\]=\$l\[(\d+)\];(\$location=\d+;self::tick\(\$fuel,\$execution_budget\);)\$l\[(\d+)\]=self::pop\(\$s\);~',static fn($m)=>$m[2].'$l['.$m[3].']=$l['.$m[1].'];',$checked);
				if($count>1){
					$checked=$this->compile_stack_run($run,$checkpoints);
				}
				$code.=$checked;
				$checked='';
				$count=0;
				$run=[];
				$checkpoints=[];
			};
			foreach($ops as$index=>[$op,$a]){
				$offset=unpack('V',$positions,$index*4)[1];
				$location=self::compiler_location($op,$index,$offset);
				$safe=in_array($op,[0xa7,0xac,0xad,0xc0,0xc1,0xc2,0xc3,0xc4,0x67,0x68,0x69,0x79,0x7a,0x7b,1,0x41,0x42,0x43,0x44,0x20,0x21,0x22,0x1a,0x45,0x50,0x46,0x47,0x48,0x49,0x4a,0x4b,0x4c,0x4d,0x4e,0x4f,0x51,0x52,0x53,0x54,0x55,0x56,0x57,0x58,0x59,0x5a,0x6a,0x6b,0x6c,0x71,0x72,0x73,0x74,0x75,0x76,0x77,0x78,0x7c,0x7d,0x7e,0x83,0x84,0x85,0x86,0x87,0x88,0x89,0x8a],true);
				if($op===0xfd&&(is_string($a)||(in_array($a[0],[77,78,79,80,81],true)||self::simd_integer_info($a[0])!==null))){
					$safe=true;
				}
				if(!$safe){
					$flush();
				}
				$begin=strlen($code);
				$code.=$location.$tick;
				if(in_array($op,[2,3,4,0x1f],true)){
					$n=++$id;
					$base='$b'.$n;
					$start='start'.$n;
					$end='end'.$n;
					$arity=$a[0];
					$params=count($a[4]);
					$nested=array_merge([[$op===3?$params:$arity,$base,$op===3?$start:$end]],$labels);
					$body=$emit($a[1],$nested,$a[5]);
					if($body===null){
						return null;
					}
					if($op===4){
						$other=$emit($a[2],$nested,$a[6]);
						if($other===null){
							return null;
						}
						$code.='$c'.$n.'=array_pop($s);';
					}
					$code.=$base.'=count($s)-'.$params.';'.$start.':'.$location.$tick;
					if($op===0x1f){
						$code.='try{'.$body.'}catch(\Wasm\ThrownException $ex){';
						foreach($a[7]as[$kind,$tag,$label]){
							[$ca,$cb,$cd]=$labels[$label];
							$code.='if('.($tag===null?'true':'$ex->tag===$instance->tags['.$tag.']').'){';
							$code.='$s=array_slice($s,0,'.$base.');';
							if($tag!==null){
								$code.='$s=array_merge($s,$ex->payload);';
							}
							if($kind%2){
								$code.='$s[]=$ex;';
							}
							$code.='self::branch($s,'.$cb.','.$ca.');goto '.$cd.';}';
						}
						$code.='throw $ex;}';
					}else{
						$code.=$op===4?'if($c'.$n.'){'.$body.'}else{'.$other.'}':$body;
					}
					$code.=$end.':if(count($s)!=='.$base.'+'.$arity.')throw new \Wasm\Exception("Invalid block result");';
				}elseif($op===0xfb&&is_array($a)&&in_array($a[0],[24,25],true)){
					[$sub,$type,$label]=$a;
					[$arity,$base,$dest]=$labels[$label];
					$code.='$ref=self::pop($s);$s[]=$ref;if('.($sub===25?'!':'').'$instance->gc_matches($ref,'.$type.')){self::branch($s,'.$base.','.$arity.');goto '.$dest.';}';
				}elseif(in_array($op,[12,13,14,15,0xd5,0xd6],true)){
					$branch=function(int$t)use($labels):string{
						[$arity,$base,$dest]=$labels[$t];
						return'self::branch($s,'.$base.','.$arity.');goto '.$dest.';';
					};
					if($op===12||$op===15){
						$code.=$branch($op===15?count($labels)-1:$a);
					}elseif($op===0xd5){
						$code.='$ref=self::pop($s);if(in_array($ref,[-1,null],true)){'.$branch($a).'}$s[]=$ref;';
					}elseif($op===0xd6){
						$code.='$ref=self::pop($s);if(!in_array($ref,[-1,null],true)){$s[]=$ref;'.$branch($a).'}';
					}elseif($op===13){
						$code.='if(array_pop($s)!==0){'.$branch($a).'}';
					}else{
						$code.='$idx=array_pop($s)&0xffffffff;';
						foreach(array_slice($a,0,-1)as$i=>$t){
							$code.='if($idx==='.$i.'){'.$branch($t).'}';
						}
						$code.=$branch($a[count($a)-1]);
					}
				}else{
					switch($op){
						case 8:$code.='$instance->throw_tag('.$a.',$s);';
							break;
						case 10:$code.='$ex=self::pop($s);if($ex===null)throw new \Wasm\TrapException("Null exception reference");throw $ex;';
							break;
						case 0:$code.='throw new \Wasm\UnreachableException("Unreachable");';
							break;
						case 1:break;
						case 0xfd:$code.='$instance->simd_memory('.(is_float($a)?F32Bits::literal($a):($a===PHP_INT_MIN?'PHP_INT_MIN':var_export($a,true))).',$s);';
							break;
						case 0x41:case 0x42:case 0x43:case 0x44:$code.='$s[]='.(is_float($a)?F32Bits::literal($a):($a===PHP_INT_MIN?'PHP_INT_MIN':var_export($a,true))).';';
							break;
						case 0x20:$code.='$s[]=$l['.(int)$a.'];';
							break;
						case 0x21:$code.='$l['.(int)$a.']=self::pop($s);';
							break;
						case 0x22:$code.='$l['.(int)$a.']=$s[count($s)-1];';
							break;
						case 0x23:$code.='$s[]=$instance->read_global('.(int)$a.');';
							break;
						case 0x24:$code.='$instance->write_global('.(int)$a.',self::pop($s));';
							break;
						case 0x1a:$code.='self::pop($s);';
							break;
						case 0x1b:case 0x1c:$code.='self::select($s);';
							break;
						case 0xd0:case 0xd2:$code.='$s[]='.($op===0xd2?(string)$a:(((($a>=0x20000&&in_array($this->type_metadata[$a&0xffff]['kind']??'',['struct','array'],true))||($a>=0x69&&$a<=0x74))&&!in_array($a,[0x70,0x73],true))?'null':'-1')).';';
							break;
						case 0xd4:$code.='$ref=self::pop($s);if(in_array($ref,[-1,null],true))throw new \Wasm\TrapException("Null reference");$s[]=$ref;';
							break;
						case 0xd3:$code.='$y=self::pop($s);$x=self::pop($s);$s[]=(int)(($x instanceof \Wasm\I31Ref && $y instanceof \Wasm\I31Ref)?$x->bits===$y->bits:$x===$y);';
							break;
						case 0xfb:if($a===26||$a===27){
							$code.='$s[]=$instance->gc_convert(self::pop($s),'.$a.');';
							break;
						}
							if(is_array($a)){
								[$sub,$t,$field]=$a;
								if($sub>=20){
									$code.='$ref=self::pop($s);$ok=$instance->gc_matches($ref,'.$t.');';
									$code.=$sub<=21?'$s[]=(int)$ok;':'if(!$ok)throw new \Wasm\TrapException("Reference cast failed");$s[]=$ref;';
									break;
								}
								if($sub>=6){
									if($sub===15){
										$code.='$ref=self::pop($s);if(!$ref instanceof \Wasm\ArrayRef)throw new \Wasm\TrapException("Null array reference");$s[]=count($ref->elements);';
										break;
									}
									[$v,$m]=$this->type_metadata[$t]['fields'][0];
									$packed=in_array($v,[0x77,0x78],true);
									$mask=$v===0x77?65535:255;
									$val=$packed?'($value&'.$mask.')':'$instance->gc_store($value,'.$v.')';
									if(in_array($sub,[9,10,18,19],true)){
										$code.='$instance->gc_segment('.$sub.','.$field.','.$v.',$s,$fuel,'.$t.');';
										break;
									}
									if($sub===16){
										$code.='$n=self::pop($s);$value=self::pop($s);$i=self::pop($s);$ref=self::pop($s);if(!$ref instanceof \Wasm\ArrayRef)throw new \Wasm\TrapException("Null array reference");$ref->range($i,$n);$fuel-=$n;if($fuel<0)throw new \Wasm\ResourceLimitException("Fuel exhausted");$ref->fill($i,'.$val.',$n);';
										break;
									}
									if($sub===17){
										$code.='$n=self::pop($s);$si=self::pop($s);$src=self::pop($s);$di=self::pop($s);$dst=self::pop($s);if(!$src instanceof \Wasm\ArrayRef || !$dst instanceof \Wasm\ArrayRef)throw new \Wasm\TrapException("Null array reference");$dst->range($di,$n);$src->range($si,$n);$fuel-=$n;if($fuel<0)throw new \Wasm\ResourceLimitException("Fuel exhausted");$dst->copy($di,$src,$si,$n);';
										break;
									}
									if($sub===6||$sub===7){
										$default=self::is_abstract_ref($v)||$v>=0x10000?'null':($v===0x7b?'str_repeat("\\0",16)':(in_array($v,[0x7c,0x7d],true)?'0.0':'0'));
										$code.='$n=self::pop($s);$value='.($sub===6?'self::pop($s)':$default).';$s[]=\Wasm\ArrayRef::allocate($n,'.$val.',$instance,'.$t.');';
									}elseif($sub===8){
										$code.='$elements=[];for($i=0;$i<'.$field.';$i++){$value=self::pop($s);$elements[]='.$val.';}$s[]=new \Wasm\ArrayRef(array_reverse($elements),$instance,'.$t.');';
									}else{
										if($sub===14){
											$code.='$value=self::pop($s);';
										}
										$code.='$i=self::pop($s);$ref=self::pop($s);if(!$ref instanceof \Wasm\ArrayRef)throw new \Wasm\TrapException("Null array reference");$i=$ref->index($i);';
										if($sub===14){
											$code.='$ref->elements[$i]='.$val.';';
										}else{
											$code.='$value=$ref->elements[$i];';
											$code.=$sub===12?'$s[]=$value>'.($mask>>1).'?$value-'.($mask+1).':$value;':'$s[]=$instance->gc_load($value,'.$v.');';
										}
									}
									break;
								}
								$fields=$this->type_metadata[$t]['fields'];
								if($sub<=1){
									$code.='$fields=[];';
									foreach(array_reverse($fields,true)as$i=>[$v,$m]){
										$expr=$sub===0?'self::pop($s)':(self::is_abstract_ref($v)||$v>=0x10000?'null':($v===0x7b?'str_repeat("\\0",16)':(in_array($v,[0x7c,0x7d],true)?'0.0':'0')));
										if($v===0x77||$v===0x78){
											$expr='('.$expr.'&'.($v===0x77?65535:255).')';
										}
										$code.='$fields['.$i.']=$instance->gc_store('.$expr.','.$v.');';
									}
									$code.='$s[]=new \Wasm\StructRef($fields,$instance,'.$t.');';
								}else{
									[$v,$m]=$fields[$field];
									$mask=$v===0x77?65535:255;
									if($sub===5){
										$code.='$value=self::pop($s);';
									}
									$code.='$ref=self::pop($s);if(!$ref instanceof \Wasm\StructRef)throw new \Wasm\TrapException("Null struct reference");';
									if($sub===5){
										$code.='$ref->fields['.$field.']='.(in_array($v,[0x77,0x78],true)?'($value&'.$mask.')':'$instance->gc_store($value,'.$v.')').';';
									}else{
										$code.='$value=$ref->fields['.$field.'];';
										$code.=$sub===3?'$s[]=$value>'.($mask>>1).'?$value-'.($mask+1).':$value;':'$s[]=$instance->gc_load($value,'.$v.');';
									}
								}
								break;
							}
							if($a===28){
								$code.='$s[]=new \Wasm\I31Ref(self::pop($s));';
							}else{
								$code.='$ref=self::pop($s);if(!$ref instanceof \Wasm\I31Ref)throw new \Wasm\TrapException("Null i31 reference");$s[]='.$a.'===29 && $ref->bits>=0x40000000?$ref->bits-0x80000000:$ref->bits;';
							}
							break;
						case 0xd1:$code.='$s[]=(int)in_array(self::pop($s),[-1,null],true);';
							break;
						case 0x25:case 0x26:$code.='$instance->table_access('.$op.','.(int)$a.',$s);';
							break;
						case 0x15:$code.='return [$instance->tail_ref('.$a.',$s)];';
							break;
						case 0x13:$code.='return [$instance->tail_indirect('.var_export($a,true).',$s)];';
							break;
						case 0x12:$code.='return [$instance->tail_call('.$a.',$s)];';
							break;
						case 0x10:case 0x11:case 0x14:
							$code.='$instance->compiled_call('.$op.','.(is_float($a)?F32Bits::literal($a):($a===PHP_INT_MIN?'PHP_INT_MIN':var_export($a,true))).',$s,$fuel,$depth);';
							break;
						case 0x28:case 0x29:case 0x2a:case 0x2b:case 0x2c:case 0x2d:case 0x2e:case 0x2f:
						case 0x30:case 0x31:case 0x32:case 0x33:case 0x34:case 0x35:case 0x36:case 0x37:case 0x38:case 0x39:case 0x3a:case 0x3b:case 0x3c:case 0x3d:case 0x3e:case 0x3f:case 0x40:
							if($op>=0x28&&$op<=0x3e){
								[$off,$mi]=is_array($a)?$a:[$a,0];
								if(in_array($op,[0x28,0x29,0x2b,0x2c,0x2d,0x2e,0x2f,0x30,0x31,0x32,0x33,0x34,0x35,0x36,0x37,0x39,0x3a,0x3b,0x3c,0x3d,0x3e],true)){
									$code.='$instance->mem'.$op.'($s,'.$off.','.$mi.');';
									break;
								}
							}
							$code.='$instance->compiled_memory('.$op.','.(is_float($a)?F32Bits::literal($a):($a===PHP_INT_MIN?'PHP_INT_MIN':var_export($a,true))).',$s,$fuel);';
							break;
						case 0xfc:
							if(is_int($a)&&$a<8){
								$code.='$s[]=self::saturate('.$a.',self::pop($s));';
								break;
							}
							if(is_array($a)&&$a[0]>=12&&$a[0]<=17){
								$code.='$instance->bulk_table('.(is_float($a)?F32Bits::literal($a):($a===PHP_INT_MIN?'PHP_INT_MIN':var_export($a,true))).',$s,$fuel);';
								break;
							}
							if(is_array($a)&&$a[0]>=8&&$a[0]<=11){
								$code.='$instance->bulk_memory('.(is_float($a)?F32Bits::literal($a):($a===PHP_INT_MIN?'PHP_INT_MIN':var_export($a,true))).',$s,$fuel);';
								break;
							}
							if(!in_array($a,[10,11],true)){
								return null;
							}
							$code.='$instance->compiled_memory(252,'.$a.',$s,$fuel);';
							break;
						case 0x45:case 0x50:$code.='$s[]=(int)(self::pop($s)===0);';
							break;
						default:
							if(!($op>=0x46&&$op<=0xc4)){
								return null;
							}
							[$inputs]=self::numeric_signature($op);
							if(self::division_expression($op,'$x','$y')===null){
								$code.='self::stack_numeric($s,'.$op.','.(count($inputs)===2?'true':'false').');';
								break;
							}
							$code.='$y=self::pop($s);$x='.(count($inputs)===2?'self::pop($s)':'$y').';$s[]='.(self::division_expression($op,'$x','$y')??'self::numeric('.$op.',$x,$y)').';';
					}
				}
				if($safe){
					$checked.=substr($code,$begin);
					$run[]=[$op,$a];
					$checkpoints[]=$location.$tick;
					++$count;
					$code=substr($code,0,$begin);
				}
			}
			$flush();
			return$code;
		};
		$code=$emit($ops,[[$q,'0','finish']],$positions);
		if($code===null){
			return null;
		}
		return'return function(array $l,int &$fuel,int $depth,?\Wasm\ExecutionBudget $execution_budget=null):array{$instance=$this;'.' $s=[];try{'.$code.'finish:return $s;}catch(\Wasm\Exception $e){'.self::compiler_trap_location().'throw $e;}};';
	}
}
