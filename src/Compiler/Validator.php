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
final class Validator{
	use ReferenceSubtyping;
	use Numeric;
	use Simd;
	public function __construct(private array$globals,private array$signatures,private array$types,private array$tables,private \Closure$charge,private array$memories=[],private array$tags=[],private array$functionTypes=[],private array$type_metadata=[]){}
	private function addr(int$i):int{
		return($this->memories[$i]->wide??false)?0x7e:0x7f;
	}
	private function resultsSubtype(array$a,array$b):bool{
		if(count($a)!==count($b)){
			return false;
		}
		foreach($a as$i=>$t){
			if(!$this->reference_subtype($t,$b[$i])){
				return false;
			}
		}
		return true;
	}
	// Each control frame has its own operand floor and unreachable state.
	public function validate(array$ops,array$locals,array$stack,array$labels,array$result,array$params=[],array$initialized=[]):void{
		($this->charge)(1+count($stack)+count($labels)+count($params)+count($result));
		$floor=count($stack);
		$stack=array_merge($stack,$params);
		$dead=false;
		$pop=function(?int$expected=null)use(&$stack,&$dead,$floor):?int{
			if(count($stack)===$floor){
				if($dead){
					return$expected;
				}
				throw new \Wasm\Compiler\ValidationException('Validation: stack underflow');
			}
			$actual=array_pop($stack);
			if($expected!==null&&$actual!==null&&!($actual===-1?($expected>=0x10000||self::is_abstract_ref($expected)):$this->reference_subtype($actual,$expected))){
				throw new \Wasm\Compiler\ValidationException('Validation: type mismatch');
			}
			return$actual;
		};
		$target=function(int$i)use($labels):array{
			if(!array_key_exists($i,$labels)){
				throw new \Wasm\Compiler\ValidationException('Validation: invalid branch');
			}
			return$labels[$i];
		};
		$kill=function()use(&$stack,&$dead,$floor):void{
			$stack=array_slice($stack,0,$floor);
			$dead=true;
		};
		foreach($ops as[$op,$a]){
			($this->charge)(1);
			$in=[];
			$out=null;
			switch($op){
				case 0:$kill();
					break;
				case 1:break;
				case 8:foreach(array_reverse($this->tags[$a])as$v){
					$pop($v);
				}
					$kill();
					break;
				case 10:$pop(0x69);
					$kill();
					break;
				case 2:case 3:case 4:case 0x1f:
					if($op===4){
						$pop(0x7f);
					}
					$t=$a[3];
					$params=$a[4];
					($this->charge)(count($params));
					foreach(array_reverse($params)as$v){
						$pop($v);
					}
					$nested=array_merge([$op===3?$params:$t],$labels);
					if($op===0x1f){
						foreach($a[7]as[$kind,$tag,$label]){
							$types=$tag===null?[]:$this->tags[$tag];
							if($kind%2){
								$types[]=0x169;
							}
							if(!$this->resultsSubtype($types,$target($label))){
								throw new ValidationException("Catch branch type mismatch");
							}
						}
					}
					$this->validate($a[1],$locals,$stack,$nested,$t,$params,$initialized);
					if($op===4){
						$this->validate($a[2],$locals,$stack,$nested,$t,$params,$initialized);
					}
					$out=$t;
					break;
				case 0x0c:case 0x0d:case 0x0e:case 0x0f:
					if($op===0x0d||$op===0x0e){
						$pop(0x7f);
					}
					$t=$target($op===0x0f?count($labels)-1:($op===0x0e?$a[0]:$a));
					if($op===0x0e){
						($this->charge)(count($a)*(1+count($t)+(count($t)>0&&count($stack)>$floor?count($stack):0)));
					}
					if($op===0x0e){
						// Every target must accept the same actual operands; polymorphic
						// unreachable operands can satisfy distinct target types.
						$saved=$stack;
						foreach($a as$i){
							$types=$target($i);
							if(count($types)!==count($t)){
								throw new ValidationException('Validation: branch table arity');
							}
							foreach(array_reverse($types)as$v){
								$pop($v);
							}
							$stack=$saved;
						}
					}
					($this->charge)(count($t));
					foreach(array_reverse($t)as$v){
						$pop($v);
					}
					if($op===0x0d){
						$out=$t;
					}else{
						$kill();
					}
					break;
				case 0x1a:$pop();
					break;
				case 0x1c:$pop(0x7f);
					$pop($a);
					$pop($a);
					$stack[]=$a;
					break;
				case 0x1b:$pop(0x7f);
					$y=$pop();
					$x=$pop($y);
					$selected=$x??$y;
					if($selected!==null&&($selected===-1||$selected>=0x10000||self::is_abstract_ref($selected))){
						throw new \Wasm\Compiler\ValidationException('Validation: reference select');
					}
					$stack[]=$selected;
					break;
				case 0x20:case 0x21:case 0x22:
					if(!isset($locals[$a])){
						throw new \Wasm\Compiler\ValidationException('Validation: local index');
					}
					if($op===0x20&&(self::is_nonnull_ref($locals[$a])||($locals[$a]>=0x10000&&$locals[$a]<0x20000))&&!isset($initialized[$a])){
						throw new ValidationException("Uninitialized local");
					}
					if($op!==0x20){
						$pop($locals[$a]);
						if((self::is_nonnull_ref($locals[$a])||($locals[$a]>=0x10000&&$locals[$a]<0x20000))){
							$initialized[$a]=true;
						}
					}
					if($op!==0x21){
						$out=$locals[$a];
					}
					break;
				case 0x23:case 0x24:
					if(!isset($this->globals[$a])||($op===0x24&&!$this->globals[$a][1])){
						throw new \Wasm\Compiler\ValidationException('Validation: global index or mutability');
					}
					if($op===0x23){
						$out=$this->globals[$a][2];
					}else{
						$pop($this->globals[$a][2]);
					}
					break;
				case 0x14:case 0x15:
					$sig=$this->types[$a]??null;
					if($sig===null||isset($this->type_metadata[$a]['kind'])){
						throw new ValidationException('Unknown reference call type');
					}
					$pop(0x20000+$a);
					if($op===0x15){
						if(!$this->resultsSubtype($sig[3],$labels[count($labels)-1])){
							throw new ValidationException('Invalid tail call signature');
						}
						foreach(array_reverse($sig[2])as$v){
							$pop($v);
						}
						$kill();
						break;
					}
					$in=$sig[2];
					$out=$sig[3];
					break;
				case 0x12:case 0x13:
					if($op===0x13){
						if(!$this->reference_subtype($this->tables[$a[1]]->type,0x70)){
							throw new ValidationException("Validation: type mismatch");
						}
						$pop($this->tables[$a[1]]->wide?0x7e:0x7f);
					}
					$sig=$op===0x13?($this->types[$a[0]]??null):($this->signatures[$a]??null);
					if($sig===null||!$this->resultsSubtype($sig[3],$labels[count($labels)-1])){
						throw new ValidationException("Invalid tail call signature");
					}
					foreach(array_reverse($sig[2])as$v){
						$pop($v);
					}
					$kill();
					break;
				case 0x10:case 0x11:
					if($op===0x11){
						if(!$this->reference_subtype($this->tables[$a[1]]->type,0x70)){
							throw new ValidationException("Validation: type mismatch");
						}
						$pop($this->tables[$a[1]]->wide?0x7e:0x7f);
					}
					$sig=($op===0x10?$this->signatures[$a]??null:$this->types[$a[0]]??null);
					if($sig===null){
						throw new \Wasm\Compiler\ValidationException('Validation: call index');
					}
					$in=$sig[2];
					$out=$sig[3];
					break;
				case 0xfd:
					$out=0x7b;
					if(is_array($a)){
						$sub=$a[0];
						if($sub>=15&&$sub<=34){
							[$n,$t,$kind]=self::simd_lane_info($sub);
							$in=$kind===0?[$t]:($kind===1?[0x7b]:[0x7b,$t]);
							if($kind===1){
								$out=$t;
							}
						}elseif(in_array($sub,[13,14],true)){
							$in=[0x7b,0x7b];
						}elseif($sub>=256&&$sub<=275){
							$in=array_fill(0,($sub>=257&&$sub<=260)?1:((($sub>=261&&$sub<=268)||$sub===275)?3:2),0x7b);
						}elseif(self::simd_conversion($sub)){
							$in=[0x7b];
						}elseif(($info=self::simd_advanced_info($sub))!==null){
							$in=in_array($info[1],['narrow','mul','q15','dot'],true)?[0x7b,0x7b]:[0x7b];
						}elseif(($info=self::simd_integer_info($sub))!==null){
							$in=match($info[1]){
								'abs','neg','popcnt'=>[0x7b],'shl','shr_s','shr_u'=>[0x7b,0x7f],default=>[0x7b,0x7b],
							};
						}elseif(($info=self::simd_compare_info($sub))!==null){
							$kind=$info[1];
							$in=match($kind){
								'not','any','all','mask'=>[0x7b],'bitselect'=>[0x7b,0x7b,0x7b],default=>[0x7b,0x7b],
							};
							if(in_array($kind,['any','all','mask'],true)){
								$out=0x7f;
							}
						}elseif(($info=self::simd_float_info($sub))!==null){
							$in=$info[2]?[0x7b,0x7b]:[0x7b];
						}elseif($sub===11||($sub>=84&&$sub<=91)){
							$in=[0x7f,0x7b];
							if($sub===11||$sub>=88){
								$out=null;
							}
						}else{
							$in=[0x7f];
						}
					}
					break;
				case 0x41:case 0x42:case 0x43:case 0x44:$out=0x7f-($op-0x41);
					break;
				case 0x30:case 0x31:case 0x32:case 0x33:case 0x34:case 0x35:$in=[0x7f];
					$out=0x7e;
					break;
				case 0x3c:case 0x3d:case 0x3e:$in=[0x7f,0x7e];
					break;
				case 0x28:case 0x29:case 0x2a:case 0x2b:case 0x2c:case 0x2d:case 0x2e:case 0x2f:
					$in=[0x7f];
					$out=match($op){
						0x29=>0x7e,0x2a=>0x7d,0x2b=>0x7c,default=>0x7f,
					};
					break;
				case 0x36:case 0x37:case 0x38:case 0x39:case 0x3a:case 0x3b:
					$in=[0x7f,match($op){
						0x37=>0x7e,0x38=>0x7d,0x39=>0x7c,default=>0x7f,
					}];
					break;
				case 0x3f:$out=0x7f;
					break;
				case 0x40:$in=[0x7f];
					$out=0x7f;
					break;
				case 0x25:$in=[$this->tables[$a]->wide?0x7e:0x7f];
					$out=$this->tables[$a]->type;
					break;
				case 0x26:$in=[$this->tables[$a]->wide?0x7e:0x7f,$this->tables[$a]->type];
					break;
				case 0xd0:$out=$a;
					break;
				case 0xd2:$out=0x10000+$this->functionTypes[$a];
					break;
				case 0xd4:case 0xd5:case 0xd6:
					$v=$pop();
					if($v!==null&&$v!==-1&&$v<0x10000&&!self::is_abstract_ref($v)){
						throw new ValidationException('Expected reference');
					}
					$nn=match($v){
						null=>-1,0x70=>0x170,0x6f=>0x16f,default=>$v>=0x20000?$v-0x10000:(self::is_abstract_ref($v)?$v|0x100:$v),
					};
					if($op===0xd4){
						$stack[]=$nn;
						break;
					}
					$t=$target($a);
					if($op===0xd6){
						if(!$t){
							throw new ValidationException('Validation: type mismatch');
						}
						$last=array_pop($t);
						if($nn!==-1&&!$this->reference_subtype($nn,$last)){
							throw new ValidationException('Validation: type mismatch');
						}
						if($nn===-1&&$last<0x10000&&!self::is_abstract_ref($last)){
							throw new ValidationException('Validation: type mismatch');
						}
					}
					foreach(array_reverse($t)as$type){
						$pop($type);
					}
					foreach($t as$v){
						$stack[]=$v;
					}
					if($op===0xd5){
						$stack[]=$nn;
					}
					break;
				case 0xd3:$in=[0x6d,0x6d];
					$out=0x7f;
					break;
				case 0xfb:if($a===26||$a===27){
					$poly=count($stack)===$floor&&$dead;
					$v=$pop($a===26?0x6f:0x6e);
					$out=($a===26?0x6e:0x6f)|(($poly||$v===null||self::is_nonnull_ref($v))?0x100:0);
					break;
				}
					if(is_array($a)){
						[$sub,$t,$field]=$a;
						if($sub===24||$sub===25){
							$source=$a[3];
							if(!$this->reference_subtype($t,$source)){
								throw new ValidationException('Invalid cast subtype');
							}
							$pop($source);
							$diff=$source;
							if(!self::is_nonnull_ref($source)&&!self::is_nonnull_ref($t)){
								$diff=$source>=0x20000?$source-0x10000:($source|0x100);
							}
							$branchType=$sub===24?$t:$diff;
							$fall=$sub===24?$diff:$t;
							$types=$target($field);
							if(!$types||!$this->reference_subtype($branchType,array_pop($types))){
								throw new ValidationException('Invalid cast branch type');
							}($this->charge)(count($types));
							foreach(array_reverse($types)as$v){
								$pop($v);
							}
							foreach($types as$v){
								$stack[]=$v;
							}
							$stack[]=$fall;
							break;
						}
						if($sub>=20){
							$heap=$t>=0x10000?($this->type_metadata[$t&0xffff]['kind']??'func'):($t&255);
							$root=match($heap){
								'struct','array',0x6a,0x6b,0x6c,0x6d,0x6e,0x71=>0x6e,'func',0x70,0x73=>0x70,0x6f,0x72=>0x6f,0x69,0x74=>0x69,default=>throw new ValidationException('Unsupported cast hierarchy'),
							};
							$in=[$root];
							$out=$sub<=21?0x7f:$t;
							break;
						}
						if($sub>=6){
							if($sub===15){
								$in=[0x6a];
								$out=0x7f;
								break;
							}[$v,$m]=$this->type_metadata[$t]['fields'][0];
							$packed=in_array($v,[0x77,0x78],true);
							$u=$packed?0x7f:$v;
							$r=0x20000+$t;
							switch($sub){
								case 9:case 18:if(!in_array($v,[0x77,0x78,0x7f,0x7e,0x7d,0x7c,0x7b],true)){
									throw new ValidationException("Expected numeric storage");
								}
								case 10:case 19:if($sub>=18){
									if(!$m){
										throw new ValidationException("Immutable array");
									}
									$in=[$r,0x7f,0x7f,0x7f];
								}else{
									$in=[0x7f,0x7f];
									$out=0x10000+$t;
								}
									break;
								case 6:$in=[$u,0x7f];
									$out=0x10000+$t;
									break;
								case 7:if(self::is_nonnull_ref($v)){
									throw new ValidationException('Non-defaultable element');
								}
									$in=[0x7f];
									$out=0x10000+$t;
									break;
								case 8:$in=array_fill(0,$field,$u);
									$out=0x10000+$t;
									break;
								case 11:case 12:case 13:if(($sub!==11)!==$packed){
									throw new ValidationException('Invalid packed access');
								}
									$in=[$r,0x7f];
									$out=$u;
									break;
								case 14:if(!$m){
									throw new ValidationException('Immutable array');
								}
									$in=[$r,0x7f,$u];
									break;
								case 16:if(!$m){
									throw new ValidationException('Immutable array');
								}
									$in=[$r,0x7f,$u,0x7f];
									break;
								case 17:if(!$m){
									throw new ValidationException('Immutable array');
								}[$sv]=$this->type_metadata[$field]['fields'][0];
									if($sv!==$v&&!(!$packed&&!in_array($sv,[0x77,0x78],true)&&$this->reference_subtype($sv,$v))){
										throw new ValidationException('Incompatible array copy');
									}
									$in=[$r,0x7f,0x20000+$field,0x7f,0x7f];
									break;
							}
							break;
						}
						$fields=$this->type_metadata[$t]['fields'];
						$unpack=fn($v)=>in_array($v,[0x77,0x78],true)?0x7f:$v;
						if($sub===0){
							$in=array_map(fn($f)=>$unpack($f[0]),$fields);
							$out=0x10000+$t;
						}elseif($sub===1){
							foreach($fields as[$v,$m]){
								if(self::is_nonnull_ref($v)){
									throw new ValidationException('Non-defaultable field');
								}
							}
							$out=0x10000+$t;
						}else{
							[$v,$m]=$fields[$field];
							$packed=in_array($v,[0x77,0x78],true);
							$in=[0x20000+$t];
							if($sub===5){
								if(!$m){
									throw new ValidationException('Immutable field');
								}
								$in[]=$unpack($v);
							}else{
								if(($sub!==2)!==$packed){
									throw new ValidationException('Invalid packed field access');
								}
								$out=$unpack($v);
							}
						}
						break;
					}
					$in=[$a===28?0x7f:0x6c];
					$out=$a===28?0x16c:0x7f;
					break;
				case 0xd1:$v=$pop();
					if($v!==null&&$v!==-1&&$v<0x10000&&!self::is_abstract_ref($v)){
						throw new \Wasm\Compiler\ValidationException("Expected reference");
					}
					$out=0x7f;
					break;
				case 0xfc:if(is_array($a)){
					if(in_array($a[0],[8,10,11,12,14],true)){
						$in=[0x7f,0x7f,0x7f];
					}elseif($a[0]===15){
						$in=[$this->tables[$a[1]]->type,0x7f];
						$out=0x7f;
					}elseif($a[0]===16){
						$out=0x7f;
					}elseif($a[0]===17){
						$in=[0x7f,$this->tables[$a[1]]->type,0x7f];
					}
					break;
				}
					if($a>=12){
						switch($a){
							case 12:case 14:$in=[0x7f,0x7f,0x7f];
								break;
							case 15:$in=[0x70,0x7f];
								$out=0x7f;
								break;
							case 16:$out=0x7f;
								break;
							case 17:$in=[0x7f,0x70,0x7f];
								break;
						}
						break;
					}
					if($a<8){
						$in=[($a&2)?0x7c:0x7d];
						$out=$a<4?0x7f:0x7e;
					}else{
						$in=[0x7f,0x7f,0x7f];
					}
					break;
				case 0x45:$in=[0x7f];
					$out=0x7f;
					break;
				case 0x50:$in=[0x7e];
					$out=0x7f;
					break;
				case 0xa7:$in=[0x7e];
					$out=0x7f;
					break;
				case 0xac:case 0xad:$in=[0x7f];
					$out=0x7e;
					break;
				case 0xb7:case 0xb8:$in=[0x7f];
					$out=0x7c;
					break;
				case 0xbb:$in=[0x7d];
					$out=0x7c;
					break;
				case 0xb6:$in=[0x7c];
					$out=0x7d;
					break;
				default:
					[$in,$out]=self::numeric_signature($op);
			}
			if($op>=0x28&&$op<=0x3e){
				$in[0]=$this->addr(is_array($a)?$a[1]:0);
			}
			if($op===0x3f||$op===0x40){
				$out=$this->addr($a);
				if($op===0x40){
					$in=[$out];
				}
			}
			if($op===0xfd&&is_array($a)&&($a[0]<=11||($a[0]>=84&&$a[0]<=93))){
				$in[0]=$this->addr($a[2]);
			}
			if($op===0xfc&&is_array($a)&&$a[0]>=12&&$a[0]!==13){
				$t=$this->tables[$a[0]===12?$a[2]:$a[1]];
				$w=$t->wide?0x7e:0x7f;
				switch($a[0]){
					case 12:$in=[$w,0x7f,0x7f];
						break;
					case 14:$v=$this->tables[$a[2]]->wide?0x7e:0x7f;
						$in=[$w,$v,max($w,$v)];
						break;
					case 15:$in=[$t->type,$w];
						$out=$w;
						break;
					case 16:$out=$w;
						break;
					case 17:$in=[$w,$t->type,$w];
						break;
				}
			}
			if($op===0xfc&&is_array($a)){
				if($a[0]===8){
					$in=[$this->addr($a[2]),0x7f,0x7f];
				}
				if($a[0]===10){
					$in=[$this->addr($a[1]),$this->addr($a[2]),max($this->addr($a[1]),$this->addr($a[2]))];
				}
				if($a[0]===11){
					$in=[$this->addr($a[1]),0x7f,$this->addr($a[1])];
				}
			}
			($this->charge)(count($in)+(is_array($out)?count($out):0));
			foreach(array_reverse($in)as$t){
				$pop($t);
			}
			if(is_array($out)){
				foreach($out as$v){
					$stack[]=$v;
				}
			}elseif($out!==null){
				$stack[]=$out;
			}
			if(count($stack)>10000){
				throw new \Wasm\Compiler\ResourceLimitException('Validation: stack limit');
			}
		}
		foreach(array_reverse($result)as$v){
			$pop($v);
		}
		if(count($stack)!==$floor){
			throw new \Wasm\Compiler\ValidationException('Validation: extra operands');
		}
	}
}
