<?php
declare(strict_types=1);
namespace Wasm\Interpreter;
use Wasm\{Module,ModuleInstance,Memory,GlobalValue,TableBudget,Table,FunctionRef,RuntimeConfig,ExecutionBudget,Exception,LinkingException,UnreachableException};
/** Internal, file-free instruction dispatch. Closures are bound to the shared module scope. */
final class Interpreter{
	/** Bound to ModuleInstance so storage and reference semantics are shared with AOT. */
	public static function gc_dispatch():\Closure{
		return function(int|array$a,array&$s,int&$fuel):void{
			if(is_int($a)){
				if($a===26||$a===27){
					$s[]=$this->gc_convert(self::pop($s),$a);
				}elseif($a===28){
					$s[]=new \Wasm\I31Ref(self::pop($s));
				}else{
					$ref=self::pop($s);
					if(!$ref instanceof \Wasm\I31Ref){
						throw new \Wasm\TrapException('Null i31 reference');
					}
					$s[]=$a===29&&$ref->bits>=0x40000000?$ref->bits-0x80000000:$ref->bits;
				}
				return;
			}
			[$sub,$t,$field]=$a;
			if($sub>=20){
				$ref=self::pop($s);
				$ok=$this->gc_matches($ref,$t);
				if($sub<=21){
					$s[]=(int)$ok;
				}else{
					if(!$ok){
						throw new \Wasm\TrapException('Reference cast failed');
					}
					$s[]=$ref;
				}
				return;
			}
			$default=fn($v)=>$v===0x7b?str_repeat("\0",16):(in_array($v,[0x7c,0x7d],true)?0.0:(in_array($v,[0x7f,0x7e,0x77,0x78],true)?0:($this->gc_function_storage($v)?-1:null)));
			$store=fn($value,$v)=>$v===0x77?($value&65535):($v===0x78?($value&255):$this->gc_store($value,$v));
			$load=function($value,$v,$signed){
				$mask=$v===0x77?65535:255;
				return$signed&&$value>($mask>>1)?$value-($mask+1):$this->gc_load($value,$v);
			};
			if($sub===15){
				$ref=self::pop($s);
				if(!$ref instanceof \Wasm\ArrayRef){
					throw new \Wasm\TrapException('Null array reference');
				}
				$s[]=count($ref->elements);
				return;
			}
			$fields=$this->type_metadata[$t]['fields'];
			if($sub<=1){
				$values=[];
				foreach(array_reverse($fields,true)as$i=>[$v]){
					$values[$i]=$store($sub===0?self::pop($s):$default($v),$v);
				}
				$s[]=new \Wasm\StructRef($values,$this,$t);
				return;
			}
			if($sub<=5){
				[$v]=$fields[$field];
				if($sub===5){
					$value=self::pop($s);
				}
				$ref=self::pop($s);
				if(!$ref instanceof \Wasm\StructRef){
					throw new \Wasm\TrapException('Null struct reference');
				}
				if($sub===5){
					$ref->fields[$field]=$store($value,$v);
				}else{
					$s[]=$load($ref->fields[$field],$v,$sub===3);
				}
				return;
			}
			[$v]=$fields[0];
			if(in_array($sub,[9,10,18,19],true)){
				$this->gc_segment($sub,$field,$v,$s,$fuel,$t);
				return;
			}
			if($sub===6||$sub===7){
				$n=self::pop($s);
				$value=$sub===6?self::pop($s):$default($v);
				$s[]=\Wasm\ArrayRef::allocate($n,$store($value,$v),$this,$t);
				return;
			}
			if($sub===8){
				$values=[];
				for($i=0;$i<$field;$i++){
					$values[]=$store(self::pop($s),$v);
				}
				$s[]=new \Wasm\ArrayRef(array_reverse($values),$this,$t);
				return;
			}
			if($sub===17){
				$n=self::pop($s);
				$si=self::pop($s);
				$src=self::pop($s);
				$di=self::pop($s);
				$dst=self::pop($s);
				if(!$src instanceof \Wasm\ArrayRef||!$dst instanceof \Wasm\ArrayRef){
					throw new \Wasm\TrapException('Null array reference');
				}
				$dst->range($di,$n);
				$src->range($si,$n);
				$fuel-=$n;
				if($fuel<0){
					throw new \Wasm\ResourceLimitException('Fuel exhausted');
				}
				$dst->copy($di,$src,$si,$n);
				return;
			}
			if($sub===16){
				$n=self::pop($s);
			}
			if($sub===14||$sub===16){
				$value=self::pop($s);
			}
			$i=self::pop($s);
			$ref=self::pop($s);
			if(!$ref instanceof \Wasm\ArrayRef){
				throw new \Wasm\TrapException('Null array reference');
			}
			if($sub===16){
				$ref->range($i,$n);
				$fuel-=$n;
				if($fuel<0){
					throw new \Wasm\ResourceLimitException('Fuel exhausted');
				}
				$ref->fill($i,$store($value,$v),$n);
				return;
			}
			$i=$ref->index($i);
			if($sub===14){
				$ref->elements[$i]=$store($value,$v);
			}else{
				$s[]=$load($ref->elements[$i],$v,$sub===12);
			}
		};
	}
	/** Decode packed diagnostic offsets once, including nested control bodies. */
	public static function prepare_ops(array$ops,string$positions):array{
		$offsets=unpack('V*',$positions);
		foreach($ops as$i=>&$instruction){
			[$op,$a]=$instruction;
			if(in_array($op,[2,3,4,0x1f],true)){
				$a[1]=self::prepare_ops($a[1],$a[5]);
				if($op!==0x1f){
					$a[2]=self::prepare_ops($a[2],$a[6]);
				}
				$instruction[1]=$a;
			}
			$instruction[2]=$offsets[$i+1];
		}
		unset($instruction);
		return$ops;
	}
	/** Flatten prepared bodies; synthetic jumps do not consume guest fuel. */
	public static function flatten_ops(array$ops,array&$code):void{
		foreach($ops as$index=>[$op,$a,$offset]){
			$pc=count($code);
			$code[]=[$op,$a,$offset,$index];
			if(!in_array($op,[2,3,4,0x1f],true)){
				continue;
			}
			$body=$a[1];
			$other=$a[2];
			unset($a[1],$a[2],$a[5],$a[6]);
			self::flatten_ops($body,$code);
			$jump=count($code);
			$code[]=[-1,null,0,0];
			$alternate=count($code);
			if($op===4){
				self::flatten_ops($other,$code);
			}
			$end=count($code);
			$code[]=[-2,null,0,0];
			$code[$jump][1]=$end;
			$a[1]=$pc+1;
			$a[2]=$alternate;
			$a[5]=$end+1;
			$code[$pc][1]=$a;
		}
	}
	public static function instantiate(array$fields,array$plan,?int$start,array$imports,?ExecutionBudget$budget,?RuntimeConfig$config):Module{
		$config??=new RuntimeConfig();
		$initialize=function(array$imports,$memory_budget,$table_budget)use($fields,$plan,$start){
			foreach($fields as$key=>$value){
				$this->$key=$value;
			}
			$data=[];
			$elements=[];
			$evaluate=function(?array$expr,bool$reference=false,bool$gc_expression=false){
				if($expr===null){
					throw new Exception('Unsupported interpreted constant expression');
				}
				$stack=[];
				$fuel=PHP_INT_MAX;
				$gc=Interpreter::gc_dispatch()->bindTo($this,ModuleInstance::class);
				foreach($expr as[$op,$arg]){
					if($op===0xfb){
						$gc($arg,$stack,$fuel);
					}elseif($op===0x23){
						$stack[]=$reference&&!$gc_expression?$this->globals[$arg][0]->get():$this->read_global($arg);
					}elseif($op===0xd2){
						$stack[]=$gc_expression?$arg:$this->table_ref($arg);
					}elseif(in_array($op,[0x6a,0x6b,0x6c,0x7c,0x7d,0x7e],true)){
						$y=self::pop($stack);
						$x=self::pop($stack);
						$stack[]=self::numeric($op,$x,$y);
					}else{
						$stack[]=$arg;
					}
				}
				return$stack[0];
			};
			foreach($plan as$p){
				switch($p[0]){
					case'tag':$this->tags[]=new \Wasm\Tag($p[2],$this,$p[1]);
						break;
					case'tag_import':
						$tag=$imports[$p[1]][$p[2]]??null;
						if(!$tag instanceof \Wasm\Tag||!$tag->matches_import($this,$p[3],$p[4])){
							throw new LinkingException('Incompatible tag import');
						}
						$this->tags[]=$tag;
						break;
					case'function':
						$target=$imports[$p[1]][$p[2]]??null;
						if(!is_callable($target)&&!$target instanceof FunctionRef){
							throw new LinkingException('Missing function import');
						}
						if($target instanceof FunctionRef&&!$this->matches_function($target,$p[3])){
							throw new LinkingException('Linked function signature mismatch');
						}
						$this->host_functions[]=$target;
						break;
					case'memory':$this->add_memory(new Memory($p[1],min($p[2],$this->max_memory_pages),$this->budget(),$memory_budget,$p[3],$p[2]),true);
						break;
					case'memory_import':
						$mem=$imports[$p[1]][$p[2]]??null;
						if(!$mem instanceof Memory||$mem->wide!==$p[5]||$mem->size()<$p[3]||$mem->declared_maximum()>$p[4]){
							throw new LinkingException('Incompatible memory import');
						}
						$this->add_memory($mem);
						break;
					case'global_import':
						$g=$imports[$p[1]][$p[2]]??null;
						if(!$g instanceof GlobalValue||!$g->matches_import($p[3],$p[4],$p[5],$this)){
							throw new LinkingException('Incompatible global import');
						}
						$this->globals[]=[$g,$p[4],$p[3]];
						$this->imported_globals++;
						break;
					case'global':
						$t=$p[1];
						$v=$evaluate($p[3],$t>=0x10000||!in_array($t,[0x7f,0x7e,0x7d,0x7c,0x7b],true),$this->is_composite_global($t)||in_array($t&255,[0x6a,0x6b,0x6c,0x6d,0x6e,0x71],true));
						$this->globals[]=[new GlobalValue($v,$p[2],$t,$t>=0x10000?$this->types[$t&0xffff]:null,$this),$p[2],$t];
						break;
					case'table_import':
						$table=$imports[$p[1]][$p[2]]??null;
						$t=$p[3];
						if(!$table instanceof Table||!$table->matches_import_type($t,$t>=0x10000?$this->types[$t&0xffff]:null,$this)||$table->wide!==$p[6]||count($table)<$p[4]||$table->maximum>$p[5]){
							throw new LinkingException('Incompatible table import');
						}
						$table->attach_budget($table_budget);
						$this->tables[]=$table;
						$this->table_max[]=$table->maximum;
						break;
					case'table':
						$t=$p[1];
						if($p[2]<0||$p[2]>10000){
							throw new \Wasm\ResourceLimitException('Table limit');
						}
						$value=$evaluate($p[5],true);
						$table=new Table($p[2],$p[3],$t,$table_budget,$p[4],$t>=0x10000?$this->types[$t&0xffff]:null,$this);
						for($j=0;$j<count($table);$j++){
							$table[$j]=$value;
						}
						$this->tables[]=$table;
						$this->table_max[]=$p[3];
						break;
					case'element':
						$segment=[];
						foreach($p[4]as$expr){
							$segment[]=$evaluate($expr,true);
						}
						if($p[2]!==null){
							$offset=$evaluate($p[3]);
							if(!$this->tables[$p[2]]->wide){
								$offset&=0xffffffff;
							}
							$elements[]=[$p[2],$offset,$segment];
						}
						$this->elements[]=$p[1]===1?$segment:[];
						break;
					case'passive':$this->data_segments[]=$p[1];
						break;
					case'data':$offset=$evaluate($p[1]);
						$data[]=[$p[4]?$offset:($offset&0xffffffff),$p[2],$p[3]];
						$this->data_segments[]='';
						break;
				}
			}
			return[$start,$data,$elements];
		};
		$factory=function()use($fields){
			$out=[];
			$n=count($this->host_functions);
			$gc=Interpreter::gc_dispatch()->bindTo($this,ModuleInstance::class);
			$binary=[];
			foreach(range(0x46,0xc4)as$op){
				$binary[$op]=count(self::numeric_signature($op)[0])===2;
			}
			foreach($fields['bodies']as$i=>[$locals,$ops,$types,$positions]){
				$q=$fields['signatures'][$i+$n][1];
				$code=[];
				Interpreter::flatten_ops(Interpreter::prepare_ops($ops,$positions),$code);
				$out[$i+$n]=function(array$l,int&$fuel,int$depth,?ExecutionBudget$execution_budget=null)use($code,$q,$gc,$binary){
					$s=[];
					$location=[0,0,0];
					// Frames: [loop start, end, opcode, arguments, base, location].
					$frames=[[0,count($code),-1,[],0,$location]];
					$pc=0;
					$length=count($code);
					try{
						while($pc<$length){
							[$op,$a,$offset,$index]=$code[$pc++];
							if($op===-1){
								$pc=$a;
								continue;
							}
							if($op===-2){
								array_pop($frames);
								continue;
							}
							$location=[$op,$index,$offset];
							$branch=null;
							try{
								self::tick($fuel,$execution_budget);
								switch($op){
									case 0:throw new UnreachableException('Unreachable');
									case 1:break;
									case 8:$this->throw_tag($a,$s);
										break;
									case 10:$ex=self::pop($s);
										if($ex===null){
											throw new \Wasm\TrapException('Null exception reference');
										}
										throw$ex;
									case 0x1f:case 2:case 3:case 4:
										$condition=$op!==4||self::pop($s)!==0;
										$base=count($s)-count($a[4]);
										self::tick($fuel,$execution_budget);
										$frames[]=[$a[1],$a[5],$op,$a,$base,$location];
										$pc=$condition?$a[1]:$a[2];
										break;
									case 12:$branch=$a;
										break;
									case 13:if(self::pop($s)!==0){
										$branch=$a;
									}
										break;
									case 14:$i=self::pop($s)&0xffffffff;
										$branch=$a[$i]??end($a);
										break;
									case 15:$branch=PHP_INT_MAX;
										break;
									case 0x23:$s[]=$this->read_global($a);
										break;
									case 0x24:$this->write_global($a,self::pop($s));
										break;
									case 0x20:$s[]=$l[$a];
										break;
									case 0x21:$l[$a]=self::pop($s);
										break;
									case 0x22:$l[$a]=$s[count($s)-1];
										break;
									case 0x1a:self::pop($s);
										break;
									case 0x1b:case 0x1c:self::select($s);
										break;
									case 0x41:case 0x42:case 0x43:case 0x44:$s[]=$a;
										break;
										// Validated i32 operands are signed 32-bit integers; their
										// sum, difference and product fit a signed 64-bit PHP int.
									case 0x6a:case 0x6b:case 0x6c:
										$y=self::pop($s);
										$x=self::pop($s);
										$s[]=self::i32(match($op){
											0x6a=>$x+$y,0x6b=>$x-$y,0x6c=>$x*$y,
										});
										break;
									case 0x45:case 0x50:$s[]=(int)(self::pop($s)===0);
										break;
									case 0x25:case 0x26:$this->table_access($op,$a,$s);
										break;
									case 0xd0:$s[]=(($a>=0x20000&&in_array($this->type_metadata[$a&0xffff]['kind']??'',['struct','array'],true))||($a>=0x69&&$a<=0x74&&!in_array($a,[0x70,0x73],true)))?null:-1;
										break;
									case 0xd2:$s[]=$a;
										break;
									case 0xd3:$y=self::pop($s);
										$x=self::pop($s);
										$s[]=(int)(($x instanceof \Wasm\I31Ref&&$y instanceof \Wasm\I31Ref)?$x->bits===$y->bits:$x===$y);
										break;
									case 0xfb:
										if(is_array($a)&&in_array($a[0],[24,25],true)){
											$ref=end($s);
											if($this->gc_matches($ref,$a[1])===($a[0]===24)){
												$branch=$a[2];
											}
										}else{
											$gc($a,$s,$fuel);
										}
										break;
									case 0xd1:$s[]=(int)in_array(self::pop($s),[-1,null],true);
										break;
									case 0xd4:$ref=self::pop($s);
										if(in_array($ref,[-1,null],true)){
											throw new \Wasm\TrapException('Null reference');
										}
										$s[]=$ref;
										break;
									case 0xd5:$ref=self::pop($s);
										if(in_array($ref,[-1,null],true)){
											$branch=$a;
											break;
										}
										$s[]=$ref;
										break;
									case 0xd6:$ref=self::pop($s);
										if(!in_array($ref,[-1,null],true)){
											$s[]=$ref;
											$branch=$a;
										}
										break;
									case 0x12:return[$this->tail_call($a,$s)];
									case 0x13:return[$this->tail_indirect($a,$s)];
									case 0x15:return[$this->tail_ref($a,$s)];
									case 0x10:case 0x11:case 0x14:$this->compiled_call($op,$a,$s,$fuel,$depth);
										break;
									case 0xfd:$this->simd_memory($a,$s);
										break;
									case 0xfc:
										if(is_int($a)&&$a<8){
											$s[]=self::saturate($a,self::pop($s));
										}elseif(is_array($a)&&$a[0]>=8&&$a[0]<=11){
											$this->bulk_memory($a,$s,$fuel);
										}elseif(in_array($a,[10,11],true)){
											$this->bulk_memory($a,$s,$fuel);
										}elseif(is_array($a)&&$a[0]>=12&&$a[0]<=17){
											$this->bulk_table($a,$s,$fuel);
										}else{
											throw new Exception('Unsupported interpreted bulk instruction');
										}
										break;
									default:
										if($op>=0x28&&$op<=0x40){
											$this->compiled_memory($op,$a,$s,$fuel);
										}elseif(isset($binary[$op])){
											self::stack_numeric($s,$op,$binary[$op]);
										}else{
											throw new Exception('Unsupported interpreted opcode: '.$op);
										}
								}
							}catch(\Wasm\ThrownException$ex){
								$caught=false;
								while(count($frames)>1){
									[,,$kind,$args,$base]=array_pop($frames);
									if($kind!==0x1f){
										continue;
									}
									foreach($args[7]as[$catchKind,$tag,$label]){
										if($tag!==null&&$ex->tag!==$this->tags[$tag]){
											continue;
										}
										$s=array_slice($s,0,$base);
										if($tag!==null){
											$s=array_merge($s,$ex->payload);
										}
										if($catchKind%2){
											$s[]=$ex;
										}
										$branch=$label;
										$caught=true;
										break 2;
									}
								}
								if(!$caught){
									throw$ex;
								}
							}
							if($branch!==null){
								while(count($frames)>1&&$branch>0){
									array_pop($frames);
									--$branch;
								}
								if(count($frames)===1){
									self::branch($s,0,$q);
									return$s;
								}
								$f=count($frames)-1;
								[,,$kind,$args,$base,$loc]=$frames[$f];
								self::branch($s,$base,$kind===3?count($args[4]):$args[0]);
								if($kind===3){
									$location=$loc;
									self::tick($fuel,$execution_budget);
									$pc=$frames[$f][0];
								}else{
									$pc=$frames[$f][1];
									array_pop($frames);
								}
							}
						}
						return$s;
					}catch(Exception$e){
						$e->record_wasm_instruction($location[0],$location[1],$depth,$location[2]);
						throw$e;
					}
				};
			}
			return$out;
		};
		return new Module(new ModuleInstance($imports,$factory,$initialize,max_memory_pages:$config->max_memory_pages,max_call_depth:$config->max_call_depth,start_fuel:$config->start_fuel,start_budget:$budget,runtime_table_budget:new TableBudget($config->max_table_elements)),$config->fuel);
	}
}
