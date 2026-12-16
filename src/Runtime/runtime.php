<?php
declare(strict_types=1);
namespace{
	if(defined('WASM2PHP_RUNTIME_ABI')){
		if(constant('WASM2PHP_RUNTIME_ABI')!=='2'){
			throw new \LogicException("Incompatible runtime");
		}
	}else{
		foreach([
			0=>'Wasm\\Exception',
			1=>'Wasm\\ResourceLimitException',
			2=>'Wasm\\ExecutionBudget',
			3=>'Wasm\\DecodeException',
			4=>'Wasm\\ValidationException',
			5=>'Wasm\\LinkingException',
			6=>'Wasm\\TrapException',
			7=>'Wasm\\MemoryAccessException',
			8=>'Wasm\\TableAccessException',
			9=>'Wasm\\ArithmeticTrapException',
			10=>'Wasm\\UnreachableException',
			11=>'Wasm\\F32Bits',
			12=>'Wasm\\GlobalValue',
			13=>'Wasm\\Table',
			14=>'Wasm\\TableBudget',
			15=>'Wasm\\MemoryBudget',
			16=>'Wasm\\Memory',
			17=>'Wasm\\FunctionRef',
			18=>'Wasm\\ModuleInstance',
			19=>'Wasm\\ScopedHostCallback',
			20=>'Wasm\\Module',
			21=>'Wasm\\RuntimeConfig',
			22=>'Wasm\\Tag',
			23=>'Wasm\\ThrownException',
		]as$class){
			if(class_exists($class,false)||interface_exists($class,false)||trait_exists($class,false)){
				throw new \LogicException("Conflicting runtime class: ".$class);
			}
		}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		final class ArrayRef{
			public function __construct(public array$elements,public readonly?ModuleInstance$owner=null,public readonly?int$type=null){}public static function allocate(int$n,mixed$v,?ModuleInstance$owner=null,?int$type=null):self{
				if($n<0||$n>1000000){
					throw new TrapException('Array allocation limit');
				}
				return new self(array_fill(0,$n,$v),$owner,$type);
			}public function range(int$i,int$n):void{
				if($i<0||$n<0||$i>count($this->elements)||$n>count($this->elements)-$i){
					throw new TrapException('Array bounds');
				}
			}public function fill(int$i,mixed$v,int$n):void{
				$this->range($i,$n);
				for($j=0;$j<$n;$j++){
					$this->elements[$i+$j]=$v;
				}
			}public function copy(int$di,self$src,int$si,int$n):void{
				$this->range($di,$n);
				$src->range($si,$n);
				$values=array_slice($src->elements,$si,$n);
				foreach($values as$j=>$v){
					$this->elements[$di+$j]=$v;
				}
			}public function index(int$i):int{
				if($i<0||$i>=count($this->elements)){
					throw new TrapException('Array bounds');
				}
				return$i;
			}
		}
		final class StructRef{
			public function __construct(public array$fields,public readonly?ModuleInstance$owner=null,public readonly?int$type=null){}
		}
		final class ExternalAnyRef{
			public function __construct(public readonly object$value){}
		}
		final class I31Ref{
			public readonly int$bits;
			public function __construct(int$value){
				$this->bits=$value&0x7fffffff;
			}
		}
		class Exception extends \RuntimeException{
			private array$wasm_frames=[];
			private?array$wasm_instruction=null;
			private?int$wasm_binary_offset=null;
			public function wasm_binary_offset():?int{
				return$this->wasm_binary_offset;
			}
			public function wasm_instruction():?array{
				return$this->wasm_instruction;
			}
			/** @internal First observed guest instruction only. */
			final public function record_wasm_instruction(int$opcode,int$index,int$depth,?int$offset=null):void{
				if($this->wasm_instruction===null){
					$this->wasm_binary_offset=$offset;
				}
				$this->wasm_instruction??=['opcode'=>$opcode,'index'=>$index,'depth'=>$depth];
			}
			/** Innermost guest frame first. No arguments or memory contents. */
			public function wasm_stack_trace():array{
				return$this->wasm_frames;
			}
			/** @internal */
			final public function append_wasm_frame(int$function,string$name,int$depth):void{
				if(count($this->wasm_frames)<257){
					$this->wasm_frames[]=['function'=>$function,'name'=>$name,'depth'=>$depth];
				}
			}
		}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		final class ResourceLimitException extends Exception{}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		/** Single-use cooperative invocation budget; not a sandbox. */
		final class ExecutionBudget{
			private?int$started=null;
			private bool$cancelled=false;
			private int$host_calls=0;
			public function __construct(public readonly int$fuel=100000,public readonly?int$timeout_ms=null,public readonly?int$max_host_calls=null,public readonly?int$max_call_depth=null){
				if($fuel<0||($timeout_ms!==null&&($timeout_ms<0||$timeout_ms>intdiv(PHP_INT_MAX,1000000)))||($max_host_calls!==null&&$max_host_calls<0)||($max_call_depth!==null&&$max_call_depth<1)){
					throw new \InvalidArgumentException('Invalid execution budget');
				}
			}
			public function begin():void{
				if($this->started!==null){
					throw new \LogicException('Execution budget is single-use');
				}
				$this->started=hrtime(true);
				$this->checkpoint();
			}
			public function cancel():void{
				$this->cancelled=true;
			}
			public function checkpoint():void{
				if($this->cancelled){
					throw new ResourceLimitException('Execution cancelled');
				}
				if($this->started!==null&&$this->timeout_ms!==null&&hrtime(true)-$this->started>=$this->timeout_ms*1000000){
					throw new ResourceLimitException('Execution deadline exceeded');
				}
			}
			public function enter(int$depth):void{
				$this->checkpoint();
				if($this->max_call_depth!==null&&$depth>=$this->max_call_depth){
					throw new ResourceLimitException('Call limit');
				}
			}
			public function host_call():void{
				$this->checkpoint();
				if($this->max_host_calls!==null&&$this->host_calls>=$this->max_host_calls){
					throw new ResourceLimitException('Host call limit');
				}
				++$this->host_calls;
			}
			public function host_calls():int{
				return$this->host_calls;
			}
		}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		class DecodeException extends Exception{}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		class ValidationException extends Exception{}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		class LinkingException extends Exception{}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		class TrapException extends Exception{}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		class MemoryAccessException extends TrapException{}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		class TableAccessException extends TrapException{}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		class ArithmeticTrapException extends TrapException{}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		class UnreachableException extends TrapException{}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		final class F32Bits{
			public static function decode(string$raw):float{
				$b=unpack('V',$raw)[1];
				if(($b&0x7f800000)===0x7f800000&&($b&0x7fffff)!==0){
					return unpack('e',pack('P',(($b&0x80000000)<<32)|0x7ff0000000000000|(($b&0x7fffff)<<29)))[1];
				}
				return unpack('g',$raw)[1];
			}
			public static function encode(float$v):string{
				$b=unpack('P',pack('e',$v))[1];
				if(($b&0x7ff0000000000000)===0x7ff0000000000000&&($b&0xfffffffffffff)!==0){
					$payload=($b>>29)&0x7fffff;
					return pack('V',(($b>>32)&0x80000000)|0x7f800000|($payload?:0x400000));
				}
				return pack('g',$v);
			}
			public static function literal(float$v):string{
				if(is_finite($v)){
					$literal=json_encode($v,JSON_PRESERVE_ZERO_FRACTION);
					if(is_string($literal)&&pack('e',(float)$literal)===pack('e',$v)){
						return$literal;
					}
				}
				return"unpack('e',hex2bin('".bin2hex(pack('e',$v))."'))[1]";
			}
		}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		final class GlobalValue{
			private mixed$value;
			public function __construct(mixed$value,public readonly bool$mutable=true,public readonly int$type=0x7f,private?array$signature=null,private?ModuleInstance$type_owner=null){
				$this->value=$this->normalize($value);
			}
			private function normalize(mixed$v):mixed{
				if($this->type_owner&&$this->type_owner->is_composite_global($this->type)){
					if(!$this->type_owner->matches_gc_global($v,$this->type)){
						throw new Exception("Invalid composite global");
					}
					return$v;
				}
				if(in_array($this->type,[0x6a,0x6b,0x6c,0x6d,0x6e,0x71,0x16a,0x16b,0x16c,0x16d,0x16e],true)){
					if($v===null&&$this->type<0x100){
						return null;
					}
					if(($v instanceof StructRef&&in_array($this->type&255,[0x6b,0x6d,0x6e],true))||($v instanceof ArrayRef&&in_array($this->type&255,[0x6a,0x6d,0x6e],true))){
						return$v;
					}
					if($v instanceof I31Ref&&in_array($this->type&255,[0x6c,0x6d,0x6e],true)){
						return$v;
					}
					throw new Exception('Invalid GC global reference');
				}
				if($this->type===0x7b){
					if(!is_string($v)||strlen($v)!==16){
						throw new \Wasm\Exception("Expected 16-byte v128 global");
					}
					return$v;
				}
				if($this->type>=0x10000){
					if($v===null&&$this->type>=0x20000){
						return null;
					}
					if(!$v instanceof FunctionRef||$this->signature===null||!($this->type_owner?$this->type_owner->matches_function($v,$this->type&0xffff):$v->owner->function_signature($v->index)===$this->signature)){
						throw new Exception('Invalid indexed global reference');
					}
					return$v;
				}
				if($this->type===0x70||$this->type===0x170){
					if(($v!==null||$this->type===0x170)&&!$v instanceof FunctionRef){
						throw new \Wasm\Exception("Expected function reference");
					}
					return$v;
				}
				if(in_array($this->type,[0x72,0x73,0x74],true)){
					if($v!==null){
						throw new Exception("Expected null reference");
					}
					return null;
				}
				if($this->type===0x69){
					if($v!==null&&!$v instanceof ThrownException){
						throw new Exception("Invalid exception reference");
					}
					return$v;
				}
				if($this->type===0x6f){
					if($v!==null&&!is_object($v)){
						throw new \Wasm\Exception("Expected external object");
					}
					return$v;
				}
				if(!is_int($v)&&!is_float($v)){
					throw new \Wasm\Exception("Expected numeric global");
				}
				if($this->type===0x7f||$this->type===0x7e){
					if(!is_int($v)){
						throw new \Wasm\Exception('Integer global requires integer');
					}
					if($this->type===0x7e){
						return$v;
					}
					$v&=0xffffffff;
					return$v>=0x80000000?$v-0x100000000:$v;
				}
				return match($this->type){
					0x7d=>F32Bits::decode(F32Bits::encode($v)),0x7c=>(float)$v,default=>throw new \Wasm\Exception('Unsupported global type'),
				};
			}
			public function matches_import(int$type,bool$mutable,?array$signature,?ModuleInstance$owner=null):bool{
				if($this->mutable!==$mutable){
					return false;
				}
				$a=$this->type;
				$b=$type;
				if($a>=0x10000&&$b>=0x10000&&$this->type_owner&&$owner){
					return$this->type_owner->matches_indexed_type($a,$owner,$b)&&(!$mutable||$owner->matches_indexed_type($b,$this->type_owner,$a));
				}
				$sub=static function(int$a,int$b,?array$as,?array$bs,?ModuleInstance$ao):bool{
					if($a>=0x10000&&$ao&&$ao->is_composite_global($a)){
						if($b>=0x10000){
							return false;
						}
						return$ao->composite_abstract_subtype($a,$b);
					}
					if($a<0x10000&&$b<0x10000&&in_array($a&255,[0x6a,0x6b,0x6c,0x6d,0x6e,0x71],true)&&in_array($b&255,[0x6a,0x6b,0x6c,0x6d,0x6e,0x71],true)){
						if($a<0x100&&$b>=0x100){
							return false;
						}
						$x=$a&255;
						$y=$b&255;
						return$x===$y||$x===0x71||$y===0x6e||($y===0x6d&&in_array($x,[0x6a,0x6b,0x6c],true));
					}
					if($a>=0x10000&&$b>=0x10000){
						return($b>=0x20000||$a<0x20000)&&$as===$bs;
					}
					return$a===$b||($a===0x16f&&$b===0x6f)||(($a===0x170||$a>=0x10000)&&$b===0x70)||($a>=0x10000&&$a<0x20000&&$b===0x170);
				};
				return$sub($a,$b,$this->signature,$signature,$this->type_owner)&&(!$mutable||$sub($b,$a,$signature,$this->signature,$owner));
			}
			public function get():mixed{
				return$this->value;
			}
			public function set(mixed$value):void{
				if(!$this->mutable){
					throw new \Wasm\Exception('Immutable global');
				}
				$this->value=$this->normalize($value);
			}
		}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		final class TailCall{
			public function __construct(public readonly int$index,public readonly array$args,public readonly?ModuleInstance$owner=null){}
		}
		final class ThrownException extends Exception{
			public function __construct(public readonly Tag$tag,public readonly array$payload){
				parent::__construct("WebAssembly exception");
			}
		}
		final class Tag{
			public function __construct(public readonly array$params,private?ModuleInstance$owner=null,private?int$type=null){}
			public function matches_import(ModuleInstance$owner,int$type,array$params):bool{
				return$this->owner===null?$this->params===$params:$this->owner->same_declared_type($this->type,$owner,$type);
			}
		}
		final class Table implements ArrayAccess,Countable,IteratorAggregate{
			private array$entries=[];
			private int$reserved=0;
			private array$import_budgets=[];
			public function attach_budget(TableBudget$budget):void{
				if($budget===$this->budget||in_array($budget,$this->import_budgets,true)){
					return;
				}
				if(!$budget->reserve(count($this))){
					throw new ResourceLimitException('Aggregate table limit');
				}
				$this->import_budgets[]=$budget;
			}
			public function detach_budget(TableBudget$budget):void{
				foreach($this->import_budgets as$i=>$b){
					if($b===$budget){
						$b->release(count($this));
						unset($this->import_budgets[$i]);
						break;
					}
				}
			}
			private function reserve(int$n):bool{
				$done=[];
				foreach(array_merge($this->budget===null?[]:[$this->budget],$this->import_budgets)as$b){
					if(!$b->reserve($n)){
						foreach($done as$d){
							$d->release($n);
						}
						return false;
					}
					$done[]=$b;
				}
				return true;
			}
			private function release(int$n):void{
				$this->budget?->release($n);
				foreach($this->import_budgets as$b){
					$b->release($n);
				}
			}
			public function __construct(int$min,public readonly int$maximum=10000,public readonly int$type=0x70,private?TableBudget$budget=null,public readonly bool$wide=false,private?array$signature=null,private?ModuleInstance$type_owner=null){
				if(!($type>=0x69&&$type<=0x74)&&!($type>=0x169&&$type<=0x174)&&$type<0x10000){
					throw new \Wasm\Exception('Invalid table type');
				}
				if($min<0||$maximum>10000||$min>$maximum){
					throw new \Wasm\Exception('Table limit');
				}
				if($this->grow($min)===-1){
					throw new \Wasm\ResourceLimitException('Aggregate table limit');
				}
			}
			public function matches_import_type(int$type,?array$signature,?ModuleInstance$owner=null):bool{
				if($this->type>=0x10000&&$type>=0x10000&&$this->type_owner&&$owner){
					return$this->type_owner->matches_indexed_type($this->type,$owner,$type)&&$owner->matches_indexed_type($type,$this->type_owner,$this->type);
				}
				if($this->type>=0x10000&&$type>=0x10000){
					return($this->type>=0x20000)===($type>=0x20000)&&$this->signature!==null&&$this->signature===$signature;
				}
				return$this->type===$type;
			}
			public function grow(int$n,mixed$value=null):int{
				$old=count($this->entries);
				if($n<0||$n>$this->maximum-$old||!$this->reserve($n)){
					return-1;
				}
				try{
					$this->entries=array_merge($this->entries,array_fill(0,$n,$value));
				}catch(Throwable$e){
					$this->release($n);
					throw$e;
				}
				$this->reserved+=$n;
				return$old;
			}
			public function __destruct(){
				if($this->reserved){
					$this->release($this->reserved);
				}
				$this->import_budgets=[];
			}
			public function __clone(){
				$n=$this->reserved;
				$this->reserved=0;
				$this->import_budgets=[];
				if(!$this->reserve($n)){
					throw new \Wasm\ResourceLimitException('Aggregate table limit');
				}
				$this->reserved=$n;
			}
			public function __serialize():array{
				throw new LogicException('Table serialization unsupported');
			}
			public function __unserialize(array$data):void{
				throw new LogicException('Table serialization unsupported');
			}
			public function count():int{
				return count($this->entries);
			}
			public function get_array_copy():array{
				return$this->entries;
			}
			public function getIterator():Traversable{
				return new ArrayIterator($this->entries);
			}
			public function offsetExists(mixed$offset):bool{
				return is_int($offset)&&isset($this->entries[$offset]);
			}
			public function offsetGet(mixed$offset):mixed{
				if(!is_int($offset)||!array_key_exists($offset,$this->entries)){
					throw new \Wasm\TableAccessException('Table bounds');
				}
				return$this->entries[$offset];
			}
			public function offsetSet(mixed$offset,mixed$value):void{
				if($offset===null||$offset===count($this->entries)){
					if($this->grow(1,$value)===-1){
						throw new \Wasm\ResourceLimitException('Table limit');
					}
					return;
				}
				if(!is_int($offset)||!array_key_exists($offset,$this->entries)){
					throw new \Wasm\TableAccessException('Table bounds');
				}
				$this->entries[$offset]=$value;
			}
			public function append(mixed$value):void{
				$this->offsetSet(null,$value);
			}
			public function offsetUnset(mixed$offset):void{
				throw new LogicException('Tables cannot shrink');
			}
		}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		final class TableBudget{
			private int$used=0;
			private int$peak=0;
			public function __construct(private readonly int$limit){
				if($limit<0){
					throw new InvalidArgumentException('Negative table quota');
				}
			}
			public function reserve(int$n):bool{
				if($n<0||$n>$this->limit-$this->used){
					return false;
				}
				$this->used+=$n;
				$this->peak=max($this->peak,$this->used);
				return true;
			}
			public function release(int$n):void{
				if($n<0||$n>$this->used){
					throw new LogicException('Invalid table release');
				}
				$this->used-=$n;
			}
			public function stats():array{
				return['limitElements'=>$this->limit,'usedElements'=>$this->used,'peakElements'=>$this->peak];
			}
		}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		final class MemoryBudget{
			private int$used=0;
			private int$peak=0;
			public function __construct(private int$limit){
				if($limit<0){
					throw new InvalidArgumentException('Negative memory quota');
				}
			}
			public function reserve(int$pages):bool{
				if($pages<0||$pages>$this->limit-$this->used){
					return false;
				}
				$this->used+=$pages;
				$this->peak=max($this->peak,$this->used);
				return true;
			}
			public function release(int$pages):void{
				if($pages<0||$pages>$this->used){
					throw new LogicException('Invalid memory release');
				}
				$this->used-=$pages;
			}
			public function stats():array{
				return['limitPages'=>$this->limit,'usedPages'=>$this->used,'peakPages'=>$this->peak];
			}
		}
	}
}
namespace Wasm{
	use ArrayAccess;
	use Countable;
	use IteratorAggregate;
	use Traversable;
	use ArrayIterator;
	use Throwable;
	use LogicException;
	use InvalidArgumentException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		final class Memory{
			private string$bytes;
			private int$reserved=0;
			private array$import_budgets=[];
			public function attach_budget(MemoryBudget$budget):void{
				if($budget===$this->budget||$budget===$this->runtime_budget||in_array($budget,$this->import_budgets,true)){
					return;
				}
				if(!$budget->reserve($this->size())){
					throw new ResourceLimitException("Aggregate memory limit");
				}
				$this->import_budgets[]=$budget;
			}
			public function detach_budget(MemoryBudget$budget):void{
				foreach($this->import_budgets as$i=>$b){
					if($b===$budget){
						$b->release($this->size());
						unset($this->import_budgets[$i]);
						break;
					}
				}
			}
			private function reserve(int$pages):bool{
				if($this->budget!==null&&!$this->budget->reserve($pages)){
					return false;
				}
				if($this->runtime_budget!==null&&!$this->runtime_budget->reserve($pages)){
					$this->budget?->release($pages);
					return false;
				}
				$done=[];
				foreach($this->import_budgets as$b){
					if(!$b->reserve($pages)){
						foreach($done as$d){
							$d->release($pages);
						}
						$this->budget?->release($pages);
						$this->runtime_budget?->release($pages);
						return false;
					}
					$done[]=$b;
				}
				$this->reserved+=$pages;
				return true;
			}
			private function release(int$pages):void{
				$this->budget?->release($pages);
				$this->runtime_budget?->release($pages);
				foreach($this->import_budgets as$b){
					$b->release($pages);
				}
				$this->reserved-=$pages;
			}
			public function __destruct(){
				if($this->reserved){
					$this->release($this->reserved);
				}
				$this->import_budgets=[];
			}
			public function __clone(){
				$pages=$this->reserved;
				$this->reserved=0;
				$this->import_budgets=[];
				if(!$this->reserve($pages)){
					throw new \Wasm\ResourceLimitException("Aggregate memory limit");
				}
			}
			public function __construct(int$min,private int$max,private?MemoryBudget$budget=null,private?MemoryBudget$runtime_budget=null,public readonly bool$wide=false,private?int$declared_max=null){
				if($declared_max!==null&&$declared_max<$max){
					throw new InvalidArgumentException("Invalid declared memory maximum");
				}
				if($min<0||$max<$min||$max>1024){
					throw new \Wasm\Exception('Memory limit');
				}
				if(!$this->reserve($min)){
					throw new \Wasm\ResourceLimitException("Aggregate memory limit");
				}
				try{
					$this->bytes=str_repeat("\0",$min*65536);
				}catch(\Throwable$e){
					$this->release($min);
					throw$e;
				}
			}
			public function maximum():int{
				return$this->max;
			}
			public function declared_maximum():int{
				return$this->declared_max??$this->max;
			}
			public function address(int$v,int$offset=0):int{
				$v=$this->wide?$v:($v&0xffffffff);
				if($v<0||$offset<0||$v>PHP_INT_MAX-$offset){
					throw new MemoryAccessException("Memory out of bounds");
				}
				return$v+$offset;
			}
			public function size():int{
				return intdiv(strlen($this->bytes),65536);
			}
			public function grow(int$pages):int{
				$old=$this->size();
				if($pages<0||$pages>$this->max-$old){
					return-1;
				}
				if(!$this->reserve($pages)){
					return-1;
				}
				try{
					$this->bytes.=str_repeat("\0",$pages*65536);
				}catch(\Throwable$e){
					$this->release($pages);
					throw$e;
				}
				return$old;
			}
			private function bounds(int$offset,int$length):void{
				if($offset<0||$length<0||$offset>strlen($this->bytes)||$length>strlen($this->bytes)-$offset){
					throw new \Wasm\MemoryAccessException('Memory out of bounds');
				}
			}
			public function read(int$offset,int$length):string{
				$this->bounds($offset,$length);
				return substr($this->bytes,$offset,$length);
			}
			public function write(int$offset,string$data):void{
				$n=strlen($data);
				$this->bounds($offset,$n);
				if($n>=256){
					$this->bytes=substr_replace($this->bytes,$data,$offset,$n);
					return;
				}
				for($i=0;$i<$n;$i++){
					$this->bytes[$offset+$i]=$data[$i];
				}
			}
		}
	}
}
namespace Wasm{
	use Closure;
	use Throwable;
	use RuntimeException;
	use LogicException;
	use InvalidArgumentException;
	use LengthException;
	use OutOfBoundsException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		final class FunctionRef{
			public function __construct(public readonly ModuleInstance$owner,public readonly int$index){}
		}
	}
}
namespace Wasm{
	use Closure;
	use Throwable;
	use RuntimeException;
	use LogicException;
	use InvalidArgumentException;
	use LengthException;
	use OutOfBoundsException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		final class ModuleInstance{
			private static function numeric_signature(int$op):array{
				static$cache=[];
				return$cache[$op]??=self::build_numeric_signature($op);
			}
			private static function build_numeric_signature(int$op):array{
				foreach([[0x45,0x4f,0x7f,0x45],[0x50,0x5a,0x7e,0x50],[0x5b,0x60,0x7d,-1],[0x61,0x66,0x7c,-1]]as[$lo,$hi,$t,$unary]){
					if($op>=$lo&&$op<=$hi){
						return[array_fill(0,$op===$unary?1:2,$t),0x7f];
					}
				}
				foreach([[0x67,0x78,0x7f,0x69],[0x79,0x8a,0x7e,0x7b],[0x8b,0x98,0x7d,0x91],[0x99,0xa6,0x7c,0x9f]]as[$lo,$hi,$t,$unary]){
					if($op>=$lo&&$op<=$hi){
						return[array_fill(0,$op<=$unary?1:2,$t),$t];
					}
				}
				$pairs=[0xa7=>[0x7e,0x7f],0xa8=>[0x7d,0x7f],0xa9=>[0x7d,0x7f],0xaa=>[0x7c,0x7f],0xab=>[0x7c,0x7f],0xac=>[0x7f,0x7e],0xad=>[0x7f,0x7e],0xae=>[0x7d,0x7e],0xaf=>[0x7d,0x7e],0xb0=>[0x7c,0x7e],0xb1=>[0x7c,0x7e],0xb2=>[0x7f,0x7d],0xb3=>[0x7f,0x7d],0xb4=>[0x7e,0x7d],0xb5=>[0x7e,0x7d],0xb6=>[0x7c,0x7d],0xb7=>[0x7f,0x7c],0xb8=>[0x7f,0x7c],0xb9=>[0x7e,0x7c],0xba=>[0x7e,0x7c],0xbb=>[0x7d,0x7c],0xbc=>[0x7d,0x7f],0xbd=>[0x7c,0x7e],0xbe=>[0x7f,0x7d],0xbf=>[0x7e,0x7c],0xc0=>[0x7f,0x7f],0xc1=>[0x7f,0x7f],0xc2=>[0x7e,0x7e],0xc3=>[0x7e,0x7e],0xc4=>[0x7e,0x7e]];
				if(!isset($pairs[$op])){
					throw new \Wasm\Exception('Unsupported numeric opcode');
				}
				return[[$pairs[$op][0]],$pairs[$op][1]];
			}
			private static function shr64(int$x,int$n):int{
				return$n===0?$x:($x>>$n)&(PHP_INT_MAX>>($n-1));
			}
			private static function ucmp(int$x,int$y):int{
				return($x^PHP_INT_MIN)<=>($y^PHP_INT_MIN);
			}
			private static function udiv(int$x,int$y):array{
				if(!$y){
					throw new \Wasm\ArithmeticTrapException('Division by zero');
				}
				if($y<0){
					return self::ucmp($x,$y)>=0?[1,self::sub64($x,$y)]:[0,$x];
				}
				if($x>=0){
					return[intdiv($x,$y),$x%$y];
				}
				if($y===1){
					return[$x,0];
				}
				if(($y&($y-1))===0){
					return[self::shr64($x,self::count_trailing_bits($y,64)),$x&($y-1)];
				}
				// Divide the unsigned half, then reconstruct and correct the remainder.
				$half=self::shr64($x,1);
				$q=intdiv($half,$y)<<1;
				$r=(($half%$y)<<1)|($x&1);
				if(self::ucmp($r,$y)>=0){
					$q++;
					$r=self::sub64($r,$y);
				}
				return[$q,$r];
			}
			private static function saturate(int$a,float$v):int{
				$wide=$a>=4;
				$unsigned=($a&1)!==0;
				$limit=2**(($wide?64:32)-($unsigned?0:1));
				if(is_nan($v)){
					$r=0;
				}elseif($v>=$limit){
					$r=$wide?($unsigned?-1:PHP_INT_MAX):($unsigned?-1:2147483647);
				}elseif($v<=($unsigned?0:-$limit)){
					$r=$unsigned?0:($wide?PHP_INT_MIN:-2147483648);
				}else{
					$r=self::numeric([0xa8,0xa9,0xaa,0xab,0xae,0xaf,0xb0,0xb1][$a],$v,$v);
				}
				return$r;
			}
			private static function division_expression(int$op,string$x,string$y):?string{
				$zero='throw new \Wasm\ArithmeticTrapException("Division by zero")';
				$trap='throw new \Wasm\ArithmeticTrapException("Integer overflow")';
				$u='('.$x.'&0xffffffff)';
				$v='('.$y.'&0xffffffff)';
				return match($op){
					0x6d,0x7f=>'('.$y.'===0?'.$zero.':(('.$x.'==='.($op===0x6d?'-2147483648':'PHP_INT_MIN').'&&'.$y.'===-1)?'.$trap.':intdiv('.$x.','.$y.')))',
					0x6e=>'('.$v.'===0?'.$zero.':self::i32(intdiv('.$u.','.$v.')))',
					0x6f,0x81=>'('.$y.'===0?'.$zero.':('.$y.'===-1?0:'.$x.'%'.$y.'))',
					0x70=>'('.$v.'===0?'.$zero.':self::i32('.$u.'%'.$v.'))',
					0x80,0x82=>'self::udiv('.$x.','.$y.')['.($op===0x80?0:1).']',
					default=>null,
				};
			}
			private static function numeric(int$op,int|float$x,int|float$y):int|float{
				if($op>=0x46&&$op<=0x66){
					if($op<=0x4f){
						$k=$op-0x46;
						$u=($x&0xffffffff)<=>($y&0xffffffff);
					}elseif($op<=0x5a){
						$k=$op-0x51;
						$u=self::ucmp($x,$y);
					}else{
						$k=$op-($op<=0x60?0x5b:0x61);
						return(int)match($k){
							0=>$x==$y,1=>$x!=$y,2=>$x<$y,3=>$x>$y,4=>$x<=$y,5=>$x>=$y,
						};
					}
					return(int)match($k){
						0=>$x===$y,1=>$x!==$y,2=>$x<$y,3=>$u<0,4=>$x>$y,5=>$u>0,6=>$x<=$y,7=>$u<=0,8=>$x>=$y,9=>$u>=0,
					};
				}
				if(($op>=0x67&&$op<=0x78)||($op>=0x79&&$op<=0x8a)){
					$wide=$op>=0x79;
					$bits=$wide?64:32;
					$k=$op-($wide?0x79:0x67);
					$n=$y&($bits-1);
					$u=$wide?$x:($x&0xffffffff);
					$v=$wide?$y:($y&0xffffffff);
					$shr=fn($a,$b)=>$wide?self::shr64($a,$b):(($a&0xffffffff)>>$b);
					if($k<=2){
						$count=0;
						for($i=0;$i<$bits;$i++){
							$bit=($x>>($k===0?$bits-1-$i:$i))&1;
							if($k===2){
								$count+=$bit;
							}elseif($bit){
								break;
							}else{
								$count++;
							}
						}
						return$count;
					}
					$r=match($k){
						3=>self::add64($x,$y),4=>self::sub64($x,$y),5=>self::mul64($x,$y),6=>$y===0?throw new \Wasm\ArithmeticTrapException('Division by zero'):(($x===($wide?PHP_INT_MIN:-2147483648)&&$y===-1)?throw new \Wasm\ArithmeticTrapException('Integer overflow'):intdiv($x,$y)),7=>$wide?self::udiv($x,$y)[0]:($v?intdiv($u,$v):throw new \Wasm\ArithmeticTrapException('Division by zero')),8=>$y===0?throw new \Wasm\ArithmeticTrapException('Division by zero'):($y===-1?0:$x%$y),9=>$wide?self::udiv($x,$y)[1]:($v?$u%$v:throw new \Wasm\ArithmeticTrapException('Division by zero')),10=>$x&$y,11=>$x|$y,12=>$x^$y,13=>$x<<$n,14=>$x>>$n,15=>$shr($x,$n),16=>$n===0?$x:($x<<$n)|$shr($x,$bits-$n),17=>$n===0?$x:$shr($x,$n)|($x<<($bits-$n)),
					};
					return$wide?$r:self::i32($r);
				}
				if($op>=0x8b&&$op<=0xa6){
					$single=$op<=0x98;
					$k=$op-($single?0x8b:0x99);
					$neg=fn($v)=>unpack('P',pack('e',$v))[1]<0;
					if(in_array($k,[0,1,13],true)){
						$bits=unpack('P',pack('e',$x))[1];
						$bits=match($k){
							0=>$bits&PHP_INT_MAX,1=>$bits^PHP_INT_MIN,13=>($bits&PHP_INT_MAX)|($neg($y)?PHP_INT_MIN:0),
						};
						return unpack('e',pack('P',$bits))[1];
					}
					$r=match($k){
						0=>abs($x),1=>-$x,2=>ceil($x),3=>floor($x),4=>$x<0?ceil($x):floor($x),5=>round($x,0,PHP_ROUND_HALF_EVEN),6=>sqrt($x),7=>$x+$y,8=>$x-$y,9=>$x*$y,10=>fdiv($x,$y),11=>is_nan($x)||is_nan($y)?NAN:($x==0&&$y==0?($neg($x)||$neg($y)?-0.0:0.0):min($x,$y)),12=>is_nan($x)||is_nan($y)?NAN:($x==0&&$y==0?($neg($x)&&$neg($y)?-0.0:0.0):max($x,$y)),13=>$neg($y)?-abs($x):abs($x),
					};
					if($k>=2&&$k<=5&&$r==0&&$neg($x)){
						$r=-0.0;
					}
					if($single&&$k>=2&&$k<=12&&is_nan($r)){
						return F32Bits::decode(pack('V',unpack('V',F32Bits::encode($r))[1]|0x400000));
					}
					if(!$single&&$k>=2&&$k<=12&&is_nan($r)){
						return unpack('e',pack('P',unpack('P',pack('e',$r))[1]|0x8000000000000))[1];
					}
					return$single?self::f32($r):$r;
				}
				if(in_array($op,[0xa8,0xa9,0xaa,0xab,0xae,0xaf,0xb0,0xb1],true)){
					$wide=$op>=0xae;
					$unsigned=($op&1)===1;
					$bits=$wide?64:32;
					$v=$x<0?ceil($x):floor($x);
					$limit=2**($bits-($unsigned?0:1));
					if(!is_finite($v)||$v>=$limit||$v<($unsigned?0:-$limit)){
						throw new \Wasm\ArithmeticTrapException(is_nan($v)?'Invalid integer conversion':'Integer overflow');
					}
					if($wide&&$unsigned&&$v>=2**63){
						return((int)($v-2**63))|PHP_INT_MIN;
					}
					return$wide?(int)$v:self::i32((int)$v);
				}
				return match($op){
					0xa7,0xac=>self::i32($x),0xad=>$x&0xffffffff,0xb2=>self::f32($x),0xb3=>self::f32($x&0xffffffff),0xb4=>self::integerFloat($x,false,24),0xb5=>self::integerFloat($x,true,24),0xb6=>self::f32(is_nan($x)?unpack('e',pack('P',unpack('P',pack('e',$x))[1]|0x8000000000000))[1]:$x),0xbb=>is_nan($x)?unpack('e',pack('P',unpack('P',pack('e',$x))[1]|0x8000000000000))[1]:$x,0xb7,0xb9=>(float)$x,0xb8=>(float)($x&0xffffffff),0xba=>self::integerFloat($x,true,53),0xbc=>self::i32(unpack('V',F32Bits::encode($x))[1]),0xbd=>unpack('P',pack('e',$x))[1],0xbe=>F32Bits::decode(pack('V',$x)),0xbf=>unpack('e',pack('P',$x))[1],0xc0=>($x<<56)>>56,0xc1,0xc3=>($x<<48)>>48,0xc2=>($x<<56)>>56,0xc4=>($x<<32)>>32,default=>throw new \Wasm\Exception('Unsupported numeric opcode'),
				};
			}
			// Round the integer magnitude once, avoiding intermediate binary64 rounding for f32.
			private static function integerFloat(int$x,bool$unsigned,int$precision):float{
				$negative=!$unsigned&&$x<0;
				$m=$negative?($x===PHP_INT_MIN?PHP_INT_MIN:-$x):$x;
				$shift=0;
				$top=$m;
				while($top<0||$top>=(1<<$precision)){
					$top=self::shr64($top,1);
					$shift++;
				}
				if($shift){
					$rest=$m&((1<<$shift)-1);
					$half=1<<($shift-1);
					if($rest>$half||($rest===$half&&($top&1))){
						$top++;
					}
				}
				$result=(float)$top*(2**$shift);
				return$negative?-$result:$result;
			}
			private static function i32(int$v):int{
				$v&=0xffffffff;
				return$v>=0x80000000?$v-0x100000000:$v;
			}
			private static function type(int$t):int{
				if(!in_array($t,[0x7f,0x7e,0x7d,0x7c,0x7b,0x70,0x6f],true)){
					throw new \Wasm\Exception('Unsupported value type');
				}
				return$t;
			}
			private static function f32(float$v):float{
				return F32Bits::decode(F32Bits::encode($v));
			}
			private function value(mixed$v,int$t):mixed{
				if($this->is_composite_global($t)||in_array($t,[0x6a,0x6b,0x6c,0x6d,0x6e,0x71,0x72,0x16a,0x16b,0x16c,0x16d,0x16e,0x171,0x172],true)){
					if(($v!==null&&!is_object($v))||!$this->gc_matches($v,$t)){
						throw new Exception('Invalid GC reference');
					}
					return$v;
				}
				if($t===0x74){
					if($v!==null){
						throw new Exception("Expected null exception reference");
					}
					return null;
				}
				if($t===0x73){
					if($v!==-1){
						throw new Exception('Expected null function reference');
					}
					return$v;
				}
				if($t>=0x169&&$t<=0x173&&!in_array($t,[0x16f,0x170],true)){
					throw new Exception('Non-null GC objects not implemented');
				}
				if($t===0x16f){
					if(!is_object($v)){
						throw new Exception("Expected non-null external reference");
					}
					return$v;
				}
				if($t===0x7b){
					if(!is_string($v)||strlen($v)!==16){
						throw new \Wasm\Exception("Expected 16-byte v128");
					}
					return$v;
				}
				if($t===0x69){
					if($v!==null&&!$v instanceof ThrownException){
						throw new Exception("Invalid exception reference");
					}
					return$v;
				}
				if($t===0x6f){
					if($v!==null&&!is_object($v)){
						throw new \Wasm\Exception("Expected external object");
					}
					return$v;
				}
				if($t>=0x10000){
					if(!is_int($v)){
						throw new Exception('Expected function reference');
					}
					if($v===-1){
						if($t<0x20000){
							throw new Exception('Expected non-null function reference');
						}
						return$v;
					}
					$ref=$this->table_ref($v);
					if(!$this->matches_function($ref,$t&0xffff)){
						throw new Exception('Invalid indexed function reference');
					}
					return$v;
				}
				if($t===0x70||$t===0x170){
					if(($t===0x170&&$v===-1)||!is_int($v)||($v!==-1&&!isset($this->functions[$v])&&!isset($this->foreign_refs[$v]))){
						throw new \Wasm\Exception("Invalid function reference");
					}
					return$v;
				}
				if($t>=0x7e){
					if(!is_int($v)){
						throw new \Wasm\Exception('Expected integer');
					}
					return$t===0x7f?self::i32($v):$v;
				}
				if(!is_float($v)&&!is_int($v)){
					throw new \Wasm\Exception('Expected number');
				}
				return$t===0x7d?self::f32((float)$v):(float)$v;
			}
			private static function sub64(int$a,int$b):int{
				$native=$a-$b;
				if(is_int($native)){
					return$native;
				}
				$lo=($a&0xffffffff)-($b&0xffffffff);
				return((($a>>32)-($b>>32)+($lo>>32))<<32)|($lo&0xffffffff);
			}
			private static function add64(int$a,int$b):int{
				$native=$a+$b;
				if(is_int($native)){
					return$native;
				}
				$lo=($a&0xffffffff)+($b&0xffffffff);
				return((($a>>32)+($b>>32)+($lo>>32))<<32)|($lo&0xffffffff);
			}
			private static function mul64(int$a,int$b):int{
				$native=$a*$b;
				if(is_int($native)){
					return$native;
				} // Never convert an overflowing float back to integer.
				// Low 32-bit product via 16-bit halves; cross terms need only 32 bits.
				$al=$a&0xffffffff;
				$bl=$b&0xffffffff;
				$a0=$al&65535;
				$a1=$al>>16;
				$b0=$bl&65535;
				$b1=$bl>>16;
				$p=$a0*$b0;
				$mid=$a0*$b1+$a1*$b0+($p>>16);
				$hi=$a1*$b1+($mid>>16)+((($a>>32)*$bl)&0xffffffff)+((($b>>32)*$al)&0xffffffff);
				return($hi<<32)|(($mid&65535)<<16)|($p&65535);
			}
			private static function pop(array&$s):mixed{
				if(!$s){
					throw new \Wasm\Exception('Stack underflow');
				}
				return array_pop($s);
			}
			// Binary search over halves; signed negative i64 values have no leading zeros.
			private static function count_leading_bits(int$x,int$bits):int{
				if($bits===32){
					$x&=0xffffffff;
				}
				if($x===0){
					return$bits;
				}
				$n=0;
				for($step=$bits>>1;$step;$step>>=1){
					$hi=$x>>$step;
					if($hi!==0){
						$x=$hi;
					}else{
						$n+=$step;
					}
				}
				return$n;
			}
			private static function count_trailing_bits(int$x,int$bits):int{
				if($bits===32){
					$x&=0xffffffff;
				}
				if($x===0){
					return$bits;
				}
				$n=0;
				for($step=$bits>>1;$step;$step>>=1){
					if(($x&((1<<$step)-1))===0){
						$n+=$step;
						$x>>=$step;
					}
				}
				return$n;
			}
			private static function count_set_bits(int$x,int$bits):int{
				if($bits===64){
					return self::count_set_bits($x>>32,32)+self::count_set_bits($x,32);
				}
				$x&=0xffffffff;
				$x=($x&0x55555555)+(($x>>1)&0x55555555);
				$x=($x&0x33333333)+(($x>>2)&0x33333333);
				$x=($x+($x>>4))&0x0f0f0f0f;
				$x+=$x>>8;
				$x+=$x>>16;
				return$x&63;
			}
			private array$compiled=[];
			public function compiled_count():int{
				return count($this->compiled);
			}
			private function mem40(array&$s,int$off,int$mi):void{
				$v=unpack('V',$this->memory($mi)->read((self::pop($s)&0xffffffff)+$off,4))[1];
				$s[]=$v>=2147483648?$v-4294967296:$v;
			}
			private function read40(int$addr,int$off,int$mi):int|float{
				$v=unpack('V',$this->memory($mi)->read(($addr&0xffffffff)+$off,4))[1];
				return$v>=2147483648?$v-4294967296:$v;
			}
			private function mem41(array&$s,int$off,int$mi):void{
				$s[]=unpack('P',$this->memory($mi)->read((self::pop($s)&0xffffffff)+$off,8))[1];
			}
			private function read41(int$addr,int$off,int$mi):int|float{
				return unpack('P',$this->memory($mi)->read(($addr&0xffffffff)+$off,8))[1];
			}
			private function mem43(array&$s,int$off,int$mi):void{
				$s[]=unpack('e',$this->memory($mi)->read((self::pop($s)&0xffffffff)+$off,8))[1];
			}
			private function read43(int$addr,int$off,int$mi):int|float{
				return unpack('e',$this->memory($mi)->read(($addr&0xffffffff)+$off,8))[1];
			}
			private function mem44(array&$s,int$off,int$mi):void{
				$v=unpack('C',$this->memory($mi)->read((self::pop($s)&0xffffffff)+$off,1))[1];
				$s[]=$v>=128?$v-256:$v;
			}
			private function read44(int$addr,int$off,int$mi):int|float{
				$v=unpack('C',$this->memory($mi)->read(($addr&0xffffffff)+$off,1))[1];
				return$v>=128?$v-256:$v;
			}
			private function mem45(array&$s,int$off,int$mi):void{
				$s[]=unpack('C',$this->memory($mi)->read((self::pop($s)&0xffffffff)+$off,1))[1];
			}
			private function read45(int$addr,int$off,int$mi):int|float{
				return unpack('C',$this->memory($mi)->read(($addr&0xffffffff)+$off,1))[1];
			}
			private function mem46(array&$s,int$off,int$mi):void{
				$v=unpack('v',$this->memory($mi)->read((self::pop($s)&0xffffffff)+$off,2))[1];
				$s[]=$v>=32768?$v-65536:$v;
			}
			private function read46(int$addr,int$off,int$mi):int|float{
				$v=unpack('v',$this->memory($mi)->read(($addr&0xffffffff)+$off,2))[1];
				return$v>=32768?$v-65536:$v;
			}
			private function mem47(array&$s,int$off,int$mi):void{
				$s[]=unpack('v',$this->memory($mi)->read((self::pop($s)&0xffffffff)+$off,2))[1];
			}
			private function read47(int$addr,int$off,int$mi):int|float{
				return unpack('v',$this->memory($mi)->read(($addr&0xffffffff)+$off,2))[1];
			}
			private function mem48(array&$s,int$off,int$mi):void{
				$v=unpack('C',$this->memory($mi)->read((self::pop($s)&0xffffffff)+$off,1))[1];
				$s[]=$v>=128?$v-256:$v;
			}
			private function read48(int$addr,int$off,int$mi):int|float{
				$v=unpack('C',$this->memory($mi)->read(($addr&0xffffffff)+$off,1))[1];
				return$v>=128?$v-256:$v;
			}
			private function mem49(array&$s,int$off,int$mi):void{
				$s[]=unpack('C',$this->memory($mi)->read((self::pop($s)&0xffffffff)+$off,1))[1];
			}
			private function read49(int$addr,int$off,int$mi):int|float{
				return unpack('C',$this->memory($mi)->read(($addr&0xffffffff)+$off,1))[1];
			}
			private function mem50(array&$s,int$off,int$mi):void{
				$v=unpack('v',$this->memory($mi)->read((self::pop($s)&0xffffffff)+$off,2))[1];
				$s[]=$v>=32768?$v-65536:$v;
			}
			private function read50(int$addr,int$off,int$mi):int|float{
				$v=unpack('v',$this->memory($mi)->read(($addr&0xffffffff)+$off,2))[1];
				return$v>=32768?$v-65536:$v;
			}
			private function mem51(array&$s,int$off,int$mi):void{
				$s[]=unpack('v',$this->memory($mi)->read((self::pop($s)&0xffffffff)+$off,2))[1];
			}
			private function read51(int$addr,int$off,int$mi):int|float{
				return unpack('v',$this->memory($mi)->read(($addr&0xffffffff)+$off,2))[1];
			}
			private function mem52(array&$s,int$off,int$mi):void{
				$v=unpack('V',$this->memory($mi)->read((self::pop($s)&0xffffffff)+$off,4))[1];
				$s[]=$v>=2147483648?$v-4294967296:$v;
			}
			private function read52(int$addr,int$off,int$mi):int|float{
				$v=unpack('V',$this->memory($mi)->read(($addr&0xffffffff)+$off,4))[1];
				return$v>=2147483648?$v-4294967296:$v;
			}
			private function mem53(array&$s,int$off,int$mi):void{
				$s[]=unpack('V',$this->memory($mi)->read((self::pop($s)&0xffffffff)+$off,4))[1];
			}
			private function read53(int$addr,int$off,int$mi):int|float{
				return unpack('V',$this->memory($mi)->read(($addr&0xffffffff)+$off,4))[1];
			}
			private function mem54(array&$s,int$off,int$mi):void{
				$v=self::pop($s);
				$this->memory($mi)->write((self::pop($s)&0xffffffff)+$off,pack('V',$v));
			}
			private function mem55(array&$s,int$off,int$mi):void{
				$v=self::pop($s);
				$this->memory($mi)->write((self::pop($s)&0xffffffff)+$off,pack('P',$v));
			}
			private function mem57(array&$s,int$off,int$mi):void{
				$v=self::pop($s);
				$this->memory($mi)->write((self::pop($s)&0xffffffff)+$off,pack('e',$v));
			}
			private function mem58(array&$s,int$off,int$mi):void{
				$v=self::pop($s);
				$this->memory($mi)->write((self::pop($s)&0xffffffff)+$off,pack('C',$v));
			}
			private function mem59(array&$s,int$off,int$mi):void{
				$v=self::pop($s);
				$this->memory($mi)->write((self::pop($s)&0xffffffff)+$off,pack('v',$v));
			}
			private function mem60(array&$s,int$off,int$mi):void{
				$v=self::pop($s);
				$this->memory($mi)->write((self::pop($s)&0xffffffff)+$off,pack('C',$v));
			}
			private function mem61(array&$s,int$off,int$mi):void{
				$v=self::pop($s);
				$this->memory($mi)->write((self::pop($s)&0xffffffff)+$off,pack('v',$v));
			}
			private function mem62(array&$s,int$off,int$mi):void{
				$v=self::pop($s);
				$this->memory($mi)->write((self::pop($s)&0xffffffff)+$off,pack('V',$v));
			}
			private static function stack_numeric(array&$s,int$op,bool$binary):void{
				$y=self::pop($s);
				$x=$binary?self::pop($s):$y;
				$s[]=self::numeric($op,$x,$y);
			}
			private static function select(array&$s):void{
				$c=self::pop($s);
				$y=self::pop($s);
				$x=self::pop($s);
				$s[]=$c?$x:$y;
			}
			private static function branch(array&$s,int$base,int$arity):void{
				if(count($s)===$base+$arity){
					return;
				}
				$s=$arity===0?array_slice($s,0,$base):array_merge(array_slice($s,0,$base),array_slice($s,-$arity));
			}
			private static function tick(int&$fuel,?\Wasm\ExecutionBudget$execution_budget):void{
				$execution_budget?->checkpoint();
				if(--$fuel<0){
					throw new \Wasm\ResourceLimitException("Fuel exhausted");
				}
			}
			private static?\WeakMap$external_any=null;
			private function gc_convert(mixed$ref,int$op):mixed{
				if($ref===null){
					return null;
				}
				if($op===27){
					return$ref instanceof ExternalAnyRef?$ref->value:$ref;
				}
				if($ref instanceof ArrayRef||$ref instanceof StructRef||$ref instanceof I31Ref){
					return$ref;
				}
				self::$external_any??=new \WeakMap();
				$cached=(self::$external_any[$ref]??null)?->get();
				if($cached!==null){
					return$cached;
				}
				$wrapped=new ExternalAnyRef($ref);
				self::$external_any[$ref]=\WeakReference::create($wrapped);
				return$wrapped;
			}
			public function is_composite_global(int$type):bool{
				return$type>=0x10000&&isset($this->type_metadata[$type&0xffff]['kind']);
			}
			public function composite_abstract_subtype(int$a,int$b):bool{
				if($a>=0x20000&&$b>=0x100){
					return false;
				}
				if($b>=0x10000||!$this->is_composite_global($a)){
					return false;
				}
				$kind=$this->type_metadata[$a&0xffff]['kind']??null;
				return in_array($b&255,[0x6d,0x6e],true)||($kind==='struct'&&($b&255)===0x6b)||($kind==='array'&&($b&255)===0x6a);
			}
			public function matches_gc_global(mixed$v,int$type):bool{
				return($v===null||$v instanceof StructRef||$v instanceof ArrayRef)&&$this->gc_matches($v,$type);
			}
			private function gc_matches(mixed$ref,int$target):bool{
				$indexed=$target>=0x10000;
				$nullable=$indexed?$target>=0x20000:$target<0x100;
				$heap=$target&255;
				if($ref===null||$ref===-1){
					return$nullable;
				}
				if($indexed){
					$type=$target&0xffff;
					if($ref instanceof ArrayRef||$ref instanceof StructRef){
						return$ref->owner!==null&&$ref->type!==null&&$ref->owner->matches_indexed_type(0x10000+$ref->type,$this,$target);
					}
					if(is_int($ref)){
						return$this->matches_function($this->table_ref($ref),$type);
					}
					return false;
				}
				return match($heap){
					0x6a=>$ref instanceof ArrayRef,0x6b=>$ref instanceof StructRef,0x6c=>$ref instanceof I31Ref,
					0x6d=>$ref instanceof ArrayRef||$ref instanceof StructRef||$ref instanceof I31Ref,
					0x6e=>$ref instanceof ExternalAnyRef||$ref instanceof ArrayRef||$ref instanceof StructRef||$ref instanceof I31Ref,
					0x70=>is_int($ref),0x6f=>true,0x69=>$ref instanceof ThrownException,default=>false,
				};
			}
			private function gc_function_storage(int$type):bool{
				return in_array($type,[0x70,0x170,0x73],true)||($type>=0x10000&&!$this->is_composite_global($type));
			}
			private function gc_store(mixed$value,int$type):mixed{
				return$this->gc_function_storage($type)&&is_int($value)?$this->table_ref($value):$value;
			}
			private function gc_load(mixed$value,int$type):mixed{
				return$this->gc_function_storage($type)?$this->local_ref($value):$value;
			}
			private function gc_segment(int$op,int$idx,int$type,array&$s,int&$fuel,int$arrayType):void{
				$n=self::pop($s)&0xffffffff;
				$offset=self::pop($s)&0xffffffff;
				$init=$op>=18;
				$dst=0;
				$ref=null;
				if($init){
					$dst=self::pop($s)&0xffffffff;
					$ref=self::pop($s);
					if(!$ref instanceof ArrayRef){
						throw new TrapException('Null array reference');
					}
					$ref->range($dst,$n);
				}
				if($op===9||$op===18){
					$bytes=$this->data_segments[$idx];
					$width=match($type){
						0x78=>1,0x77=>2,0x7f,0x7d=>4,0x7e,0x7c=>8,0x7b=>16,
					};
					if($offset>strlen($bytes)||$n>intdiv(strlen($bytes)-$offset,$width)){
						throw new MemoryAccessException('Data segment bounds');
					}
				}else{
					$segment=$this->elements[$idx];
					if($offset>count($segment)||$n>count($segment)-$offset){
						throw new TableAccessException('Element segment bounds');
					}
				}
				if($n>1000000){
					throw new TrapException('Array allocation limit');
				}
				$fuel-=$n;
				if($fuel<0){
					throw new \Wasm\ResourceLimitException('Fuel exhausted');
				}
				$values=[];
				if($op===9||$op===18){
					for($i=0;$i<$n;$i++){
						$raw=substr($bytes,$offset+$i*$width,$width);
						$value=match($type){
							0x78=>ord($raw),0x77=>unpack('v',$raw)[1],0x7f=>unpack('V',$raw)[1],0x7e=>unpack('P',$raw)[1],0x7d=>unpack('g',$raw)[1],0x7c=>unpack('e',$raw)[1],0x7b=>$raw,
						};
						if($type===0x7f&&$value>=2147483648){
							$value-=4294967296;
						}
						$values[]=$value;
					}
				}else{
					$values=array_slice($segment,$offset,$n);
				}
				if($init){
					foreach($values as$i=>$value){
						$ref->elements[$dst+$i]=$value;
					}
				}else{
					$s[]=new ArrayRef($values,$this,$arrayType);
				}
			}
			private function bulk_memory(int|array$a,array&$s,int&$fuel):void{
				if(is_array($a)){
					[$sub,$idx]=$a;
					if($sub===10||$sub===11){
						$mem=$this->memory($idx);
						$source=$this->memory($a[2]);
						$raw=self::pop($s);
						$n=($mem->wide&&$source->wide)?$raw:($raw&0xffffffff);
						$raw=self::pop($s);
						$src=$sub===10?$source->address($raw):($raw&0xffffffff);
						$dst=$mem->address(self::pop($s));
						if($n<0){
							throw new MemoryAccessException("Memory out of bounds");
						}
						$limit=$mem->size()*65536;
						$sl=$source->size()*65536;
						if($dst>$limit||$n>$limit-$dst||($sub===10&&($src>$sl||$n>$sl-$src))){
							throw new \Wasm\MemoryAccessException('Memory out of bounds');
						}
						$fuel-=intdiv($n+63,64);
						if($fuel<0){
							throw new \Wasm\ResourceLimitException('Fuel exhausted');
						}
						$mem->write($dst,$sub===10?$source->read($src,$n):str_repeat(chr($src&255),$n));
						return;
					}
					if($sub===9){
						$this->data_segments[$idx]='';
						return;
					}
					$n=self::pop($s)&0xffffffff;
					$src=self::pop($s)&0xffffffff;
					$dst=$this->memory($a[2])->address(self::pop($s));
					$segment=$this->data_segments[$idx];
					$len=strlen($segment);
					$mem=$this->memory($a[2]);
					$limit=$mem->size()*65536;
					if($src>$len||$n>$len-$src||$dst>$limit||$n>$limit-$dst){
						throw new \Wasm\MemoryAccessException('Memory init out of bounds');
					}
					$fuel-=intdiv($n+63,64);
					if($fuel<0){
						throw new \Wasm\ResourceLimitException('Fuel exhausted');
					}
					$mem->write($dst,substr($segment,$src,$n));
					return;
				}
				$this->compiled_memory(252,$a,$s,$fuel);
			}
			private function bulk_table(array$a,array&$s,int&$fuel):void{
				[$sub,$idx]=$a;
				if($sub>=14){
					$size=count($this->tables[$idx]);
					if($sub===16){
						$s[]=$size;
						return;
					}
					$n=self::pop($s);
					if(!$this->tables[$idx]->wide||($sub===14&&!$this->tables[$a[2]]->wide)){
						$n&=0xffffffff;
					}
					$v=self::pop($s);
					if($sub===15){
						if($n<0||$n>$this->table_max[$idx]-$size){
							$s[]=-1;
							return;
						}
						$fuel-=$n;
						if($fuel<0){
							throw new \Wasm\ResourceLimitException('Fuel exhausted');
						}
						$s[]=$this->tables[$idx]->grow($n,$this->gc_store($v,$this->tables[$idx]->type));
						return;
					}
					$dst=self::pop($s);
					if(!$this->tables[$idx]->wide){
						$dst&=0xffffffff;
					}
					if($sub===14&&!$this->tables[$a[2]]->wide){
						$v&=0xffffffff;
					}
					if($n<0||$dst<0||$dst>$size-$n||($sub===14&&($v<0||$v>count($this->tables[$a[2]])-$n))){
						throw new \Wasm\TableAccessException('Table bounds');
					}
					$fuel-=$n;
					if($fuel<0){
						throw new \Wasm\ResourceLimitException('Fuel exhausted');
					}
					$values=$sub===14?array_slice($this->tables[$a[2]]->get_array_copy(),$v,$n):array_fill(0,$n,$this->gc_store($v,$this->tables[$idx]->type));
					foreach($values as$i=>$value){
						$this->tables[$idx][$dst+$i]=$value;
					}
					return;
				}
				if($sub===13){
					$this->elements[$idx]=[];
					return;
				}
				if($sub===12){
					$ti=$a[2];
					$n=self::pop($s)&0xffffffff;
					$src=self::pop($s)&0xffffffff;
					$dst=self::pop($s);
					if(!$this->tables[$ti]->wide){
						$dst&=0xffffffff;
					}
					$seg=$this->elements[$idx];
					if($src+$n>count($seg)||$dst<0||$dst>count($this->tables[$ti])-$n){
						throw new \Wasm\TableAccessException('Table bounds');
					}
					$fuel-=$n;
					if($fuel<0){
						throw new \Wasm\ResourceLimitException('Fuel exhausted');
					}
					for($i=0;$i<$n;$i++){
						$this->tables[$ti][$dst+$i]=$seg[$src+$i];
					}
					return;
				}
			}
			private function table_access(int$op,int$a,array&$s):void{
				$v=$op===0x26?self::pop($s):null;
				$i=$this->tables[$a]->wide?self::pop($s):(self::pop($s)&0xffffffff);
				if($i<0||$i>=count($this->tables[$a])){
					throw new \Wasm\TableAccessException('Table bounds');
				}
				if($op===0x25){
					$s[]=$this->gc_load($this->tables[$a][$i],$this->tables[$a]->type);
				}else{
					$this->tables[$a][$i]=$this->gc_store($v,$this->tables[$a]->type);
				}
			}
			private function compiled_memory(int$op,int|array$a,array&$s,int&$fuel):void{
				$mi=0;
				if($op===0x3f||$op===0x40){
					$mi=$a??0;
				}elseif(is_array($a)){
					[$a,$mi]=$a;
				}
				switch($op){
					case 0x3f:$s[]=$this->memory($mi)->size();
						break;
					case 0x40:$s[]=$this->memory($mi)->grow($this->memory($mi)->wide?self::pop($s):(self::pop($s)&0xffffffff));
						break;
					case 0x29:case 0x2a:case 0x2b:
						$addr=$this->memory($mi)->address(self::pop($s),$a);
						$s[]=$op===0x2a?F32Bits::decode($this->memory($mi)->read($addr,4)):unpack($op===0x29?'P':'e',$this->memory($mi)->read($addr,8))[1];
						break;
					case 0x37:case 0x38:case 0x39:
						$v=self::pop($s);
						$addr=$this->memory($mi)->address(self::pop($s),$a);
						$this->memory($mi)->write($addr,($op===0x38?F32Bits::encode($v):pack($op===0x37?'P':'e',$v)));
						break;
					case 0x30:case 0x31:case 0x32:case 0x33:case 0x34:case 0x35:
						$addr=$this->memory($mi)->address(self::pop($s),$a);
						$len=1<<intdiv($op-0x30,2);
						$v=unpack(match($len){
							1=>'C',2=>'v',4=>'V',
						},$this->memory($mi)->read($addr,$len))[1];
						if(($op&1)===0&&$v>=(1<<($len*8-1))){
							$v-=1<<($len*8);
						}
						$s[]=$v;
						break;
					case 0x3c:case 0x3d:case 0x3e:
						$v=self::pop($s);
						$addr=$this->memory($mi)->address(self::pop($s),$a);
						$this->memory($mi)->write($addr,pack(match($op){
							0x3c=>'C',0x3d=>'v',0x3e=>'V',
						},$v));
						break;
					case 0x28:case 0x2c:case 0x2d:case 0x2e:case 0x2f:
						$addr=$this->memory($mi)->address(self::pop($s),$a);
						$len=match($op){
							0x28=>4,0x2e,0x2f=>2,default=>1,
						};
						$v=unpack(match($len){
							4=>'V',2=>'v',1=>'C',
						},$this->memory($mi)->read($addr,$len))[1];
						if($op===0x2c&&$v>=128){
							$v-=256;
						}
						if($op===0x2e&&$v>=32768){
							$v-=65536;
						}
						$s[]=self::i32($v);
						break;
					case 0x36:case 0x3a:case 0x3b:
						$v=self::pop($s);
						$addr=$this->memory($mi)->address(self::pop($s),$a);
						$this->memory($mi)->write($addr,pack(match($op){
							0x36=>'V',0x3a=>'C',0x3b=>'v',
						},$v));
						break;
					case 0xfc:
						$n=self::pop($s)&0xffffffff;
						$src=self::pop($s)&0xffffffff;
						$dst=self::pop($s)&0xffffffff;
						$mem=$this->memory($mi);
						$limit=$mem->size()*65536;
						if($dst>$limit||$n>$limit-$dst||($a===10&&($src>$limit||$n>$limit-$src))){
							throw new \Wasm\MemoryAccessException('Memory out of bounds');
						}
						$fuel-=intdiv($n+63,64);
						if($fuel<0){
							throw new \Wasm\ResourceLimitException('Fuel exhausted');
						}
						$mem->write($dst,$a===10?$mem->read($src,$n):str_repeat(chr($src&255),$n));
						break;
				}
			}
			private static function simd_lane_info(int$sub):array{
				return match($sub){
					15=>[1,0x7f,0],16=>[2,0x7f,0],17=>[4,0x7f,0],18=>[8,0x7e,0],19=>[4,0x7d,0],20=>[8,0x7c,0],21,22=>[1,0x7f,1],23=>[1,0x7f,2],24,25=>[2,0x7f,1],26=>[2,0x7f,2],27=>[4,0x7f,1],28=>[4,0x7f,2],29=>[8,0x7e,1],30=>[8,0x7e,2],31=>[4,0x7d,1],32=>[4,0x7d,2],33=>[8,0x7c,1],34=>[8,0x7c,2],
				};
			}
			private static function simd_conversion(int$sub):bool{
				return$sub===94||$sub===95||($sub>=248&&$sub<=255);
			}
			private static function simd_convert(int$sub,array&$s):void{
				$a=self::pop($s);
				$out='';
				$count=in_array($sub,[94,95,252,253,254,255],true)?2:4;
				for($i=0;$i<$count;$i++){
					if($sub===94){
						$out.=pack('g',unpack('e',substr($a,$i*8,8))[1]);
						continue;
					}
					if($sub===95){
						$out.=pack('e',unpack('g',substr($a,$i*4,4))[1]);
						continue;
					}
					if(in_array($sub,[250,251,254,255],true)){
						$x=unpack('V',substr($a,$i*4,4))[1];
						if(($sub&1)===0){
							$x=self::i32($x);
						}
						$out.=pack($sub>=254?'e':'g',(float)$x);
						continue;
					}
					$wide=$sub>=252;
					$x=unpack($wide?'e':'g',substr($a,$i*($wide?8:4),$wide?8:4))[1];
					$unsigned=($sub&1)!==0;
					$lo=$unsigned?0:-2147483648;
					$hi=$unsigned?4294967295:2147483647;
					$z=is_nan($x)?0:($x<=$lo?$lo:($x>=$hi?$hi:(int)$x));
					$out.=pack('V',$z);
				}
				$s[]=str_pad($out,16,"\0");
			}
			private static function simd_advanced_info(int$sub):?array{
				return match($sub){
					101=>[2,'narrow',true,0],102=>[2,'narrow',false,0],133=>[4,'narrow',true,0],134=>[4,'narrow',false,0],130=>[2,'q15',true,0],186=>[2,'dot',true,0],135=>[1,'extend',true,0],156=>[1,'mul',true,0],136=>[1,'extend',true,1],157=>[1,'mul',true,1],137=>[1,'extend',false,0],158=>[1,'mul',false,0],138=>[1,'extend',false,1],159=>[1,'mul',false,1],167=>[2,'extend',true,0],188=>[2,'mul',true,0],168=>[2,'extend',true,1],189=>[2,'mul',true,1],169=>[2,'extend',false,0],190=>[2,'mul',false,0],170=>[2,'extend',false,1],191=>[2,'mul',false,1],199=>[4,'extend',true,0],220=>[4,'mul',true,0],200=>[4,'extend',true,1],221=>[4,'mul',true,1],201=>[4,'extend',false,0],222=>[4,'mul',false,0],202=>[4,'extend',false,1],223=>[4,'mul',false,1],124=>[1,'pair',true,0],125=>[1,'pair',false,0],126=>[2,'pair',true,0],127=>[2,'pair',false,0],default=>null,
				};
			}
			private static function simd_advanced(array$info,array&$s):void{
				[$n,$op,$signed,$high]=$info;
				$binary=in_array($op,['narrow','mul','q15','dot'],true);
				$b=$binary?self::pop($s):null;
				$a=self::pop($s);
				$fmt=match($n){
					1=>'C',2=>'v',4=>'V',
				};
				$read=static function(string$v,int$i,bool$sign)use($n,$fmt):int{
					$x=unpack($fmt,substr($v,$i*$n,$n))[1];
					return$sign&&$x>=(1<<($n*8-1))?$x-(1<<($n*8)):$x;
				};
				$out='';
				$count=intdiv(16,$n);
				if($op==='narrow'){
					$bits=$n*4;
					$min=$signed?-(1<<($bits-1)):0;
					$max=$signed?(1<<($bits-1))-1:(1<<$bits)-1;
					foreach([$a,$b]as$v){
						for($i=0;$i<$count;$i++){
							$out.=pack($n===2?'C':'v',max($min,min($max,$read($v,$i,true))));
						}
					}
				}elseif($op==='q15'){
					for($i=0;$i<$count;$i++){
						$out.=pack('v',min(32767,($read($a,$i,true)*$read($b,$i,true)+16384)>>15));
					}
				}else{
					$wide=match($n){
						1=>'v',2=>'V',4=>'P',
					};
					for($i=0;$i<$count/2;$i++){
						$j=$i+$high*intdiv($count,2);
						$z=match($op){
							'extend'=>$read($a,$j,$signed),
							'mul'=>self::mul64($read($a,$j,$signed),$read($b,$j,$signed)),
							'pair'=>$read($a,2*$i,$signed)+$read($a,2*$i+1,$signed),
							'dot'=>$read($a,2*$i,true)*$read($b,2*$i,true)+$read($a,2*$i+1,true)*$read($b,2*$i+1,true),
						};
						$out.=pack($wide,$z);
					}
				}
				$s[]=$out;
			}
			private static function simd_integer_info(int$sub):?array{
				return match($sub){
					96=>[1,'abs'],97=>[1,'neg'],98=>[1,'popcnt'],107=>[1,'shl'],108=>[1,'shr_s'],109=>[1,'shr_u'],110=>[1,'add'],111=>[1,'add_sat_s'],112=>[1,'add_sat_u'],113=>[1,'sub'],114=>[1,'sub_sat_s'],115=>[1,'sub_sat_u'],118=>[1,'min_s'],119=>[1,'min_u'],120=>[1,'max_s'],121=>[1,'max_u'],123=>[1,'avgr_u'],128=>[2,'abs'],129=>[2,'neg'],139=>[2,'shl'],140=>[2,'shr_s'],141=>[2,'shr_u'],142=>[2,'add'],143=>[2,'add_sat_s'],144=>[2,'add_sat_u'],145=>[2,'sub'],146=>[2,'sub_sat_s'],147=>[2,'sub_sat_u'],149=>[2,'mul'],150=>[2,'min_s'],151=>[2,'min_u'],152=>[2,'max_s'],153=>[2,'max_u'],155=>[2,'avgr_u'],160=>[4,'abs'],161=>[4,'neg'],171=>[4,'shl'],172=>[4,'shr_s'],173=>[4,'shr_u'],174=>[4,'add'],177=>[4,'sub'],181=>[4,'mul'],182=>[4,'min_s'],183=>[4,'min_u'],184=>[4,'max_s'],185=>[4,'max_u'],192=>[8,'abs'],193=>[8,'neg'],203=>[8,'shl'],204=>[8,'shr_s'],205=>[8,'shr_u'],206=>[8,'add'],209=>[8,'sub'],213=>[8,'mul'],default=>null,
				};
			}
			private static function compiled_simd_integer(int$sub,string$x,string|int|null$y=null):string{
				$s=[$x];
				if($y!==null){
					$s[]=$y;
				}self::simd_integer(self::simd_integer_info($sub),$s);
				return$s[0];
			}
			private static function simd_integer(array$info,array&$s):void{
				[$n,$op]=$info;
				$bits=$n*8;
				$fmt=match($n){
					1=>'C',2=>'v',4=>'V',8=>'P',
				};
				$unary=in_array($op,['abs','neg','popcnt'],true);
				$shift=in_array($op,['shl','shr_s','shr_u'],true);
				$b=$unary?null:self::pop($s);
				$a=self::pop($s);
				$out='';
				$mask=$n===8?-1:(1<<$bits)-1;
				$max=$n===8?PHP_INT_MAX:(1<<($bits-1))-1;
				$min=-$max-1;
				for($i=0;$i<16;$i+=$n){
					$x=unpack($fmt,substr($a,$i,$n))[1];
					$y=$unary||$shift?0:unpack($fmt,substr($b,$i,$n))[1];
					$sx=$n===8||$x<=$max?$x:$x-($mask+1);
					$sy=$n===8||$y<=$max?$y:$y-($mask+1);
					$k=$shift?($b&($bits-1)):0;
					$z=match($op){
						'abs'=>$sx<0?self::sub64(0,$sx):$sx,'neg'=>self::sub64(0,$sx),
						'popcnt'=>substr_count(decbin($x),'1'),
						'add'=>self::add64($sx,$sy),'sub'=>self::sub64($sx,$sy),'mul'=>self::mul64($sx,$sy),
						'shl'=>$x<<$k,'shr_s'=>$sx>>$k,'shr_u'=>$n===8?self::shr64($x,$k):$x>>$k,
						'add_sat_s'=>max($min,min($max,$sx+$sy)),'sub_sat_s'=>max($min,min($max,$sx-$sy)),
						'add_sat_u'=>min($mask,$x+$y),'sub_sat_u'=>max(0,$x-$y),
						'min_s'=>min($sx,$sy),'max_s'=>max($sx,$sy),'min_u'=>min($x,$y),'max_u'=>max($x,$y),
						'avgr_u'=>($x+$y+1)>>1,
					};
					$out.=pack($fmt,$z&$mask);
				}
				$s[]=$out;
			}
			private static function simd_float_info(int$sub):?array{
				return match($sub){
					103=>[4,'ceil',false],104=>[4,'floor',false],105=>[4,'trunc',false],106=>[4,'nearest',false],116=>[8,'ceil',false],117=>[8,'floor',false],122=>[8,'trunc',false],148=>[8,'nearest',false],224=>[4,'abs',false],225=>[4,'neg',false],227=>[4,'sqrt',false],228=>[4,'add',true],229=>[4,'sub',true],230=>[4,'mul',true],231=>[4,'div',true],232=>[4,'min',true],233=>[4,'max',true],234=>[4,'pmin',true],235=>[4,'pmax',true],236=>[8,'abs',false],237=>[8,'neg',false],239=>[8,'sqrt',false],240=>[8,'add',true],241=>[8,'sub',true],242=>[8,'mul',true],243=>[8,'div',true],244=>[8,'min',true],245=>[8,'max',true],246=>[8,'pmin',true],247=>[8,'pmax',true],default=>null,
				};
			}
			private static function simd_float(array$info,array&$s):void{
				[$n,$op,$binary]=$info;
				$fmt=$n===4?'g':'e';
				$b=$binary?self::pop($s):null;
				$a=self::pop($s);
				$out='';
				for($i=0;$i<16;$i+=$n){
					$raw=substr($a,$i,$n);
					if($op==='abs'||$op==='neg'){
						$raw[$n-1]=chr($op==='abs'?(ord($raw[$n-1])&127):(ord($raw[$n-1])^128));
						$out.=$raw;
						continue;
					}
					$x=unpack($fmt,$raw)[1];
					$y=$binary?unpack($fmt,substr($b,$i,$n))[1]:0.0;
					if(in_array($op,['ceil','floor','trunc','nearest'],true)&&is_nan($x)){
						$j=$n===4?2:6;
						$raw[$j]=chr(ord($raw[$j])|($n===4?64:8));
						$out.=$raw;
						continue;
					}
					if($op==='pmin'||$op==='pmax'){
						$out.=($op==='pmin'?$y<$x:$x<$y)?substr($b,$i,$n):$raw;
						continue;
					}
					$neg=(ord($raw[$n-1])&128)!==0;
					$ny=$binary&&(ord($b[$i+$n-1])&128)!==0;
					$z=match($op){
						'ceil'=>ceil($x),'floor'=>floor($x),'trunc'=>$x<0?ceil($x):floor($x),'nearest'=>round($x,0,PHP_ROUND_HALF_EVEN),'sqrt'=>sqrt($x),'add'=>$x+$y,'sub'=>$x-$y,'mul'=>$x*$y,'div'=>fdiv($x,$y),
						'min'=>is_nan($x)||is_nan($y)?NAN:($x==0&&$y==0?($neg||$ny?-0.0:0.0):min($x,$y)),
						'max'=>is_nan($x)||is_nan($y)?NAN:($x==0&&$y==0?($neg&&$ny?-0.0:0.0):max($x,$y)),
					};
					if(in_array($op,['ceil','floor','trunc','nearest'],true)&&$z==0&&$neg){
						$z=-0.0;
					}
					$out.=pack($fmt,$z);
				}
				$s[]=$out;
			}
			private static function simd_compare_info(int$sub):?array{
				return match($sub){
					35=>[1,'eq',false],36=>[1,'ne',false],37=>[1,'lt_s',false],38=>[1,'lt_u',false],39=>[1,'gt_s',false],40=>[1,'gt_u',false],41=>[1,'le_s',false],42=>[1,'le_u',false],43=>[1,'ge_s',false],44=>[1,'ge_u',false],45=>[2,'eq',false],46=>[2,'ne',false],47=>[2,'lt_s',false],48=>[2,'lt_u',false],49=>[2,'gt_s',false],50=>[2,'gt_u',false],51=>[2,'le_s',false],52=>[2,'le_u',false],53=>[2,'ge_s',false],54=>[2,'ge_u',false],55=>[4,'eq',false],56=>[4,'ne',false],57=>[4,'lt_s',false],58=>[4,'lt_u',false],59=>[4,'gt_s',false],60=>[4,'gt_u',false],61=>[4,'le_s',false],62=>[4,'le_u',false],63=>[4,'ge_s',false],64=>[4,'ge_u',false],65=>[4,'eq',true],66=>[4,'ne',true],67=>[4,'lt',true],68=>[4,'gt',true],69=>[4,'le',true],70=>[4,'ge',true],71=>[8,'eq',true],72=>[8,'ne',true],73=>[8,'lt',true],74=>[8,'gt',true],75=>[8,'le',true],76=>[8,'ge',true],214=>[8,'eq',false],215=>[8,'ne',false],216=>[8,'lt_s',false],217=>[8,'gt_s',false],218=>[8,'le_s',false],219=>[8,'ge_s',false],77=>[0,'not',false],78=>[0,'and',false],79=>[0,'andnot',false],80=>[0,'or',false],81=>[0,'xor',false],82=>[0,'bitselect',false],83=>[0,'any',false],99=>[1,'all',false],100=>[1,'mask',false],131=>[2,'all',false],132=>[2,'mask',false],163=>[4,'all',false],164=>[4,'mask',false],195=>[8,'all',false],196=>[8,'mask',false],default=>null,
				};
			}
			private static function simd_compare(array$info,array&$s):void{
				[$n,$op,$float]=$info;
				if($op==='bitselect'){
					$m=self::pop($s);
					$b=self::pop($s);
					$a=self::pop($s);
					$s[]=($a&$m)|($b&~$m);
					return;
				}
				if($op==='not'){
					$s[]=~self::pop($s);
					return;
				}
				if($op==='any'){
					$s[]=(int)(self::pop($s)!==str_repeat("\0",16));
					return;
				}
				if($op==='all'||$op==='mask'){
					$a=self::pop($s);
					$r=0;
					for($i=0;$i<16;$i+=$n){
						if($op==='all'&&substr($a,$i,$n)===str_repeat("\0",$n)){
							$s[]=0;
							return;
						}
						if($op==='mask'){
							$r|=((ord($a[$i+$n-1])>>7)&1)<<intdiv($i,$n);
						}
					}
					$s[]=$op==='all'?1:$r;
					return;
				}
				$b=self::pop($s);
				$a=self::pop($s);
				if($n===0){
					$s[]=match($op){
						'and'=>$a&$b,'andnot'=>$a&~$b,'or'=>$a|$b,'xor'=>$a^$b,
					};
					return;
				}
				$fmt=$float?($n===4?'g':'e'):match($n){
					1=>'C',2=>'v',4=>'V',8=>'P',
				};
				$out='';
				for($i=0;$i<16;$i+=$n){
					$x=unpack($fmt,substr($a,$i,$n))[1];
					$y=unpack($fmt,substr($b,$i,$n))[1];
					if(!$float&&$n<8&&str_ends_with($op,'_s')){
						$lim=1<<($n*8-1);
						if($x>=$lim){
							$x-=2*$lim;
						}
						if($y>=$lim){
							$y-=2*$lim;
						}
					}
					$ok=match($op){
						'eq'=>$x==$y,'ne'=>$x!=$y,'lt','lt_s','lt_u'=>$x<$y,'gt','gt_s','gt_u'=>$x>$y,'le','le_s','le_u'=>$x<=$y,'ge','ge_s','ge_u'=>$x>=$y,
					};
					$out.=str_repeat($ok?"\xff":"\0",$n);
				}
				$s[]=$out;
			}
			private function simd_memory(string|array$a,array&$s):void{
				if(is_string($a)){
					$s[]=$a;
					return;
				}
				$sub=$a[0];
				if($sub>=15&&$sub<=34){
					[$n,$t,$kind]=self::simd_lane_info($sub);
					$fmt=match($t){
						0x7d=>'g',0x7c=>'e',default=>match($n){
							1=>'C',2=>'v',4=>'V',8=>'P',
						},
					};
					if($kind===1){
						$v=self::pop($s);
						$x=$t===0x7d?F32Bits::decode(substr($v,$a[1]*$n,$n)):unpack($fmt,substr($v,$a[1]*$n,$n))[1];
						if($sub===21&&$x>=128){
							$x-=256;
						}
						if($sub===24&&$x>=32768){
							$x-=65536;
						}
						if($sub===27){
							$x=self::i32($x);
						}
						$s[]=$x;
						return;
					}
					$raw=$t===0x7d?F32Bits::encode(self::pop($s)):pack($fmt,self::pop($s));
					$s[]=$kind===0?str_repeat($raw,16/$n):substr_replace(self::pop($s),$raw,$a[1]*$n,$n);
					return;
				}
				if($sub===13||$sub===14){
					$b=self::pop($s);
					$v=self::pop($s);
					$out='';
					$indices=$sub===13?$a[1]:$b;
					$source=$sub===13?$v.$b:$v;
					for($i=0;$i<16;$i++){
						$k=ord($indices[$i]);
						$out.=$k<strlen($source)?$source[$k]:"\0";
					}
					$s[]=$out;
					return;
				}
				// Choose deterministic permitted relaxed-SIMD results (unfused arithmetic).
				if($sub>=256&&$sub<=275){
					if($sub===256){
						$this->simd_memory([14],$s);
						return;
					}
					if($sub<=260){
						self::simd_convert([257=>248,258=>249,259=>252,260=>253][$sub],$s);
						return;
					}
					if($sub<=264){
						$c=self::pop($s);
						$b=self::pop($s);
						$v=self::pop($s);
						$n=$sub<=262?4:8;
						$fmt=$n===4?'g':'e';
						$out='';
						for($i=0;$i<16;$i+=$n){
							$x=unpack($fmt,substr($v,$i,$n))[1];
							$y=unpack($fmt,substr($b,$i,$n))[1];
							$z=unpack($fmt,substr($c,$i,$n))[1];
							$product=unpack($fmt,pack($fmt,$x*$y))[1];
							$out.=pack($fmt,($sub%2===0?-$product:$product)+$z);
						}
						$s[]=$out;
						return;
					}
					if($sub<=268){
						self::simd_compare([0,'bitselect',false],$s);
						return;
					}
					if($sub<=272){
						self::simd_float(self::simd_float_info([269=>232,270=>233,271=>244,272=>245][$sub]),$s);
						return;
					}
					if($sub===273){
						self::simd_advanced(self::simd_advanced_info(130),$s);
						return;
					}
					$c=$sub===275?self::pop($s):null;
					$b=self::pop($s);
					$v=self::pop($s);
					$out='';
					$n=$sub===274?2:4;
					for($i=0;$i<16;$i+=$n){
						$sum=0;
						for($j=0;$j<$n;$j++){
							$x=ord($v[$i+$j]);
							$y=ord($b[$i+$j]);
							$sum+=($x>=128?$x-256:$x)*($y>=128?$y-256:$y);
						}
						if($c!==null){
							$sum+=unpack('V',substr($c,$i,4))[1];
						}
						$out.=pack($n===2?'v':'V',$sum);
					}
					$s[]=$out;
					return;
				}
				if(self::simd_conversion($sub)){
					self::simd_convert($sub,$s);
					return;
				}
				if(($info=self::simd_advanced_info($sub))!==null){
					self::simd_advanced($info,$s);
					return;
				}
				if(($info=self::simd_integer_info($sub))!==null){
					self::simd_integer($info,$s);
					return;
				}
				if(($info=self::simd_compare_info($sub))!==null){
					self::simd_compare($info,$s);
					return;
				}
				if(($info=self::simd_float_info($sub))!==null){
					self::simd_float($info,$s);
					return;
				}
				[$sub,$offset,$mi]=$a;
				$mem=$this->memory($mi);
				if($sub>=84&&$sub<=91){
					$n=1<<($sub%4);
					$v=self::pop($s);
					$addr=$mem->address(self::pop($s),$offset);
					$pos=$a[3]*$n;
					if($sub>=88){
						$mem->write($addr,substr($v,$pos,$n));
					}else{
						$s[]=substr_replace($v,$mem->read($addr,$n),$pos,$n);
					}
					return;
				}
				if($sub===11){
					$v=self::pop($s);
					$mem->write($mem->address(self::pop($s),$offset),$v);
					return;
				}
				$addr=$mem->address(self::pop($s),$offset);
				if($sub===0){
					$s[]=$mem->read($addr,16);
					return;
				}
				if($sub>=7&&$sub<=10){
					$n=1<<($sub-7);
					$s[]=str_repeat($mem->read($addr,$n),16/$n);
					return;
				}
				if($sub===92||$sub===93){
					$n=$sub===92?4:8;
					$s[]=$mem->read($addr,$n).str_repeat("\0",16-$n);
					return;
				}
				$n=1<<intdiv($sub-1,2);
				$raw=$mem->read($addr,8);
				$out='';
				for($i=0;$i<8;$i+=$n){
					$lane=substr($raw,$i,$n);
					$out.=$lane.str_repeat(($sub&1)&&(ord($lane[$n-1])&128)?"\xff":"\0",$n);
				}
				$s[]=$out;
			}
			private function throw_tag(int$i,array&$s):never{
				$tag=$this->tags[$i];
				$n=count($tag->params);
				throw new ThrownException($tag,$n?array_splice($s,-$n):[]);
			}
			private function tail_call(int$index,array&$s):TailCall{
				$n=$this->signatures[$index][0];
				return new TailCall($index,$n?array_splice($s,-$n):[]);
			}
			private function tail_indirect(array$a,array&$s):TailCall{
				$index=$this->tables[$a[1]]->wide?self::pop($s):(self::pop($s)&0xffffffff);
				$f=$this->tables[$a[1]][$index];
				if(!$f instanceof FunctionRef){
					throw new \Wasm\TrapException('Uninitialized element '.$index);
				}
				if(!$this->matches_function($f,$a[0])){
					throw new \Wasm\TrapException('Indirect call type mismatch');
				}
				$n=$this->types[$a[0]][0];
				return new TailCall($f->index,$n?array_splice($s,-$n):[],$f->owner);
			}
			private function tail_ref(int$type,array&$s):TailCall{
				$f=$this->table_ref(self::pop($s));
				if($f===null){
					throw new \Wasm\TrapException('Null function reference');
				}
				if(!$this->matches_function($f,$type)){
					throw new \Wasm\TrapException('Reference call type mismatch');
				}
				$n=$this->types[$type][0];
				return new TailCall($f->index,$n?array_splice($s,-$n):[],$f->owner);
			}
			private function compiled_call(int$op,int|array$a,array&$s,int&$fuel,int$depth):void{
				switch($op){
					case 0x14:
						$call=$this->tail_ref($a,$s);
						$owner=$call->owner;
						[,$q,$pt,$rt]=$this->types[$a];
						$v=$this->run_foreign($owner,$call->index,$call->args,$fuel,$depth+1,$pt,$rt);
						if($q>1){
							$s=array_merge($s,$v);
						}elseif($q===1){
							$s[]=$v;
						}
						return;
					case 0x11:
						$index=$this->tables[$a[1]]->wide?self::pop($s):(self::pop($s)&0xffffffff);
						$f=$this->tables[$a[1]][$index];
						if(!$f instanceof FunctionRef){
							throw new \Wasm\TrapException('Uninitialized element '.$index);
						}
						if(!$this->matches_function($f,$a[0])){
							throw new \Wasm\TrapException('Indirect call type mismatch');
						}
						$owner=$f->owner;
						$a=$f->index;
						if($owner!==$this){
							[$argc,$q,$pt,$rt]=$owner->signatures[$a];
							$argv=$argc?array_splice($s,-$argc):[];
							$v=$this->run_foreign($owner,$a,$argv,$fuel,$depth+1,$pt,$rt);
							if($q>1){
								$s=array_merge($s,$v);
							}elseif($q===1){
								$s[]=$v;
							}
							return;
						}
					case 0x10:
						if(!isset($this->functions[$a])){
							throw new \Wasm\Exception('Invalid call');
						}
						[$argc,$q]=$this->signatures[$a];
						$argv=[];
						if(count($s)<$argc){
							throw new \Wasm\Exception('Stack underflow');
						}
						if($argc){
							$argv=array_splice($s,-$argc);
						}
						$v=$this->run($a,$argv,$fuel,$depth+1);
						if($q>1){
							$s=array_merge($s,$v);
						}elseif($q===1){
							$s[]=$v;
						}
						return;
				}
			}
			// Translate only funcref slots; numeric and external references are unchanged.
			private function run_foreign(ModuleInstance$owner,int$f,array$args,int&$fuel,int$depth,array$pt,array$rt):mixed{
				if($owner!==$this){
					$args=$owner->translate_references($this,$args,$pt);
				}
				$was_running=$owner->running;
				$previous_budget=$owner->execution_budget;
				$owner->execution_budget=$this->execution_budget??$previous_budget;
				$owner->running=true;
				try{
					$v=$owner->run($f,$args,$fuel,$depth);
				}finally{
					$owner->running=$was_running;
					$owner->execution_budget=$previous_budget;
				}
				if($owner===$this){
					return$v;
				}
				if(count($rt)===1){
					return($rt[0]===0x70||$rt[0]===0x170||$rt[0]>=0x10000)?$this->translate_references($owner,[$v],$rt)[0]:$v;
				}
				if(count($rt)>1){
					$v=$this->translate_references($owner,$v,$rt);
				}
				return$v;
			}
			private function run(int$f,array$args,int&$fuel,int$depth):mixed{
				$owner=$this;
				$result_types=$this->signatures[$f][3]??[];
				$saved=[];
				try{
					while(true){
						$v=$owner->run_body($f,$args,$fuel,$depth);
						if(!$v instanceof TailCall){
							if($owner===$this){
								return$v;
							}
							if(count($result_types)===1){
								return$this->translate_references($owner,[$v],$result_types)[0];
							}
							if(count($result_types)>1){
								return$this->translate_references($owner,$v,$result_types);
							}
							return$v;
						}
						$next=$v->owner??$owner;
						$args=$v->args;
						if($next!==$owner){
							$args=$next->translate_references($owner,$args,$next->signatures[$v->index][2]);
							$id=spl_object_id($next);
							if(!isset($saved[$id])){
								$saved[$id]=[$next,$next->running,$next->execution_budget];
							}
							$next->execution_budget=$owner->execution_budget??$next->execution_budget;
							$next->running=true;
						}
						$owner=$next;
						$f=$v->index;
					}
				}catch(\Wasm\Exception$e){
					$e->append_wasm_frame($f,isset($owner->functions[$f])?$owner->function_name($f):('function#'.$f),$depth);
					throw$e;
				}finally{
					foreach($saved as[$module,$running,$budget]){
						$module->running=$running;
						$module->execution_budget=$budget;
					}
				}
			}
			private function run_body(int$f,array$args,int&$fuel,int$depth):mixed{
				$this->execution_budget?->enter($depth);
				if($depth>=$this->max_call_depth){
					throw new \Wasm\ResourceLimitException('Call limit');
				}
				if(!isset($this->functions[$f])){
					throw new \Wasm\Exception('Invalid function');
				}
				[$p,$q,$pt,$rt]=$this->signatures[$f];
				if(count($args)!==$p){
					throw new \Wasm\Exception('Argument count');
				}
				foreach($args as$i=>$v){
					$args[$i]=$this->value($v,$pt[$i]);
				}
				if(isset($this->host_functions[$f])){
					$this->execution_budget?->checkpoint();
					if(--$fuel<0){
						throw new \Wasm\ResourceLimitException('Fuel exhausted');
					}
					$target=$this->host_functions[$f];
					if($target instanceof FunctionRef){
						return$this->run_foreign($target->owner,$target->index,$args,$fuel,$depth+1,$pt,$rt);
					}
					$this->execution_budget?->host_call();
					try{
						if($target instanceof ScopedHostCallback){
							$active=true;
							$nested=function(string$name,array$argv=[])use(&$active,&$fuel,$depth){
								if(!$active){
									throw new \LogicException('Expired host invocation scope');
								}
								if(!isset($this->exports[$name])){
									throw new \Wasm\Exception('Unknown export');
								}
								return$this->run($this->exports[$name],array_values($argv),$fuel,$depth+1);
							};
							try{
								$value=$target($nested,...$args);
							}finally{
								$active=false;
							}
						}else{
							$value=$target(...$args);
						}
					}catch(Throwable$e){
						if($e instanceof WasiExit||($this->execution_budget!==null&&$e instanceof \Wasm\ResourceLimitException)){
							throw$e;
						}
						throw new \Wasm\Exception('Host function failed',0,$e);
					}
					$this->execution_budget?->checkpoint();
					if($q===0&&$value===null){
						return null;
					}
					if($q>0){
						try{
							return$this->results($q===1?[$value]:$value,$rt);
						}catch(RuntimeException$e){
							throw new \Wasm\Exception('Invalid host result',0,$e);
						}
					}
					throw new \Wasm\Exception('Invalid host result');
				}
				$fn=$this->compiled[$f]??throw new LogicException('Missing compiled function');
				$l=array_merge($args,$this->bodies[$f-count($this->host_functions)][0]);
				$values=$fn($l,$fuel,$depth,$this->execution_budget);
				if(count($values)===1&&$values[0]instanceof TailCall){
					return$values[0];
				}
				return$this->results($values,$rt);
			}
			private function results(mixed$values,array$types):mixed{
				if(!is_array($values)||!array_is_list($values)||count($values)!==count($types)){
					throw new \Wasm\Exception('Invalid result stack');
				}
				foreach($types as$i=>$t){
					$values[$i]=$this->value($values[$i],$t);
				}
				return match(count($types)){
					0=>null,1=>$values[0],default=>$values,
				};
			}
			private?\Wasm\ExecutionBudget$execution_budget=null;
			private?Memory$memory=null;
			private array$memories=[];
			private?TableBudget$import_table_budget=null;
			public function __destruct(){
				if($this->import_table_budget!==null){
					foreach($this->tables as$table){
						$table->detach_budget($this->import_table_budget);
					}
				}
				if($this->memory_budget!==null){
					foreach($this->memories as$mem){
						$mem->detach_budget($this->memory_budget);
					}
				}
			}
			private?MemoryBudget$memory_budget=null;
			private function budget():MemoryBudget{
				return$this->memory_budget??=new MemoryBudget($this->max_memory_pages);
			}
			private function add_memory(Memory$mem,bool$defined=false):void{
				if(count($this->memories)>=16){
					throw new \Wasm\ResourceLimitException("Aggregate memory limit");
				}
				if(!$defined){
					$mem->attach_budget($this->budget());
				}
				$this->memories[]=$mem;
				$this->memory??=$mem;
			}
			private array$foreign_refs=[];
			private array$foreign_ref_index=[];
			private array$tables=[];
			private array$table_max=[];
			private array$elements=[];
			private array$element_types=[];
			private array$declared_refs=[];
			public function memory(int$index=0):Memory{
				return$this->memories[$index]??throw new \Wasm\Exception("No memory");
			}
			private array$types=[];
			private array$functions=[];
			private array$exports=[];
			private array$bodies=[];
			private array$signatures=[];
			private array$type_metadata=[];
			public function matches_function(FunctionRef$ref,int$type):bool{
				$owner=$ref->owner;
				$i=$owner->functions[$ref->index]??null;
				if($i===null||!isset($this->types[$type])){
					return false;
				}
				if(!isset($owner->type_metadata[$i],$this->type_metadata[$type])){
					return$owner->types[$i]===$this->types[$type];
				}
				$memo=[];
				while($i!==null){
					if($owner->equivalent_type($i,$this,$type,$memo)){
						return true;
					}
					$i=$owner->type_metadata[$i]['supertype'];
				}
				return false;
			}
			public function matches_indexed_type(int$a,ModuleInstance$other,int$b):bool{
				if($a>=0x20000&&$b<0x20000){
					return false;
				}
				$i=$a&0xffff;
				$j=$b&0xffff;
				if(!isset($this->types[$i],$other->types[$j])){
					return false;
				}
				if(!isset($this->type_metadata[$i],$other->type_metadata[$j])){
					return$this->types[$i]===$other->types[$j];
				}
				$memo=[];
				while($i!==null){
					if($this->equivalent_type($i,$other,$j,$memo)){
						return true;
					}
					$i=$this->type_metadata[$i]['supertype'];
				}
				return false;
			}
			public function same_declared_type(int$a,ModuleInstance$other,int$b):bool{
				$memo=[];
				return$this->equivalent_type($a,$other,$b,$memo);
			}
			// Compare complete recursive groups, with internal references relative to the group.
			private function equivalent_type(int$a,ModuleInstance$other,int$b,array&$memo):bool{
				if($this===$other&&$a===$b){
					return true;
				}
				$key="$a:$b";
				if(isset($memo[$key])){
					return$memo[$key];
				}
				$x=$this->type_metadata[$a]??null;
				$y=$other->type_metadata[$b]??null;
				if($x===null||$y===null){
					return false;
				}
				$as=$x['group_start'];
				$bs=$y['group_start'];
				$n=$x['group_end']-$as;
				if($a-$as!==$b-$bs||$n!==$y['group_end']-$bs){
					return$memo[$key]=false;
				}
				$ref=function(int$i,int$j)use($as,$bs,$n,&$memo,$other):bool{
					$inside=$i>=$as&&$i<$as+$n;
					$insideOther=$j>=$bs&&$j<$bs+$n;
					if($inside||$insideOther){
						return$inside&&$insideOther&&$i-$as===$j-$bs;
					}
					return$this->equivalent_type($i,$other,$j,$memo);
				};
				for($k=0;$k<$n;$k++){
					$u=$this->type_metadata[$as+$k];
					$v=$other->type_metadata[$bs+$k];
					if(($u['kind']??'func')!==($v['kind']??'func')){
						return$memo[$key]=false;
					}
					$uf=$u['fields']??[];
					$vf=$v['fields']??[];
					if(count($uf)!==count($vf)){
						return$memo[$key]=false;
					}
					foreach($uf as$slot=>[$t,$m]){
						[$w,$z]=$vf[$slot];
						if($m!==$z){
							return$memo[$key]=false;
						}
						if($t>=0x10000&&$w>=0x10000){
							if(($t>>16)!==($w>>16)||!$ref($t&0xffff,$w&0xffff)){
								return$memo[$key]=false;
							}
						}elseif($t!==$w){
							return$memo[$key]=false;
						}
					}
					if($u['final']!==$v['final']){
						return$memo[$key]=false;
					}
					$p=$u['supertype'];
					$q=$v['supertype'];
					if(($p===null)!==($q===null)||($p!==null&&!$ref($p,$q))){
						return$memo[$key]=false;
					}
					[$pc,$rc,$pt,$rt]=$this->types[$as+$k];
					[$qc,$sc,$qt,$st]=$other->types[$bs+$k];
					if($pc!==$qc||$rc!==$sc){
						return$memo[$key]=false;
					}
					foreach([[$pt,$qt],[$rt,$st]]as[$left,$right]){
						foreach($left as$slot=>$t){
							$w=$right[$slot];
							if($t>=0x10000&&$w>=0x10000){
								if(($t>>16)!==($w>>16)||!$ref($t&0xffff,$w&0xffff)){
									return$memo[$key]=false;
								}
							}elseif($t!==$w){
								return$memo[$key]=false;
							}
						}
					}
				}
				return$memo[$key]=true;
			}
			private array$host_functions=[];
			private array$globals=[];
			private array$global_exports=[];
			private array$export_names=[];
			private array$debug_function_names=[];
			private array$import_function_names=[];
			private array$export_function_names=[];
			private bool$debug_names_seen=false;
			/** Best-effort metadata; malformed optional payloads do not invalidate executable code. */
			public function function_name(int$index):string{
				if(!isset($this->functions[$index])){
					throw new \OutOfBoundsException('Invalid function index');
				}
				return$this->debug_function_names[$index]??$this->export_function_names[$index]??$this->import_function_names[$index]??('function#'.$index);
			}
			private int$imported_globals=0;
			private array$memory_exports=[];
			private array$table_exports=[];
			private array$tags=[];
			private array$tag_exports=[];
			public function link_exports():array{
				$out=[];
				foreach($this->exports as$name=>$i){
					$out[$name]=$this->table_ref($i);
				}
				foreach($this->memory_exports as$name=>$i){
					$out[$name]=$this->memory($i);
				}
				foreach($this->table_exports as$name=>$i){
					$out[$name]=$this->tables[$i];
				}
				foreach($this->tag_exports as$name=>$i){
					$out[$name]=$this->tags[$i];
				}
				foreach($this->global_exports as$name=>$i){
					if($this->globals[$i][0]instanceof GlobalValue){
						$out[$name]=$this->globals[$i][0];
					}
				}
				return$out;
			}
			private bool$running=false;
			private int$decoded=0;
			private array$data_segments=[];
			private?int$data_count=null;
			public function inspect():array{
				$exports=[];
				foreach($this->exports as$name=>$index){
					[$p,$q,$pt,$rt]=$this->signatures[$index];
					$names=[0x7f=>'i32',0x7e=>'i64',0x7d=>'f32',0x7c=>'f64',0x7b=>'v128',0x70=>'funcref',0x6f=>'externref'];
					$exports[]=['name'=>(string)$name,'params'=>array_map(fn($t)=>$names[$t],$pt),'result'=>$q===1?$names[$rt[0]]:($q?array_map(fn($t)=>$names[$t],$rt):null)];
				}
				return['functions'=>count($this->functions),'imports'=>count($this->host_functions),'exports'=>$exports,'memoryPages'=>$this->memory?->size(),'globals'=>array_keys($this->global_exports)];
			}
			public function get_global(string$name):mixed{
				if(!isset($this->global_exports[$name])){
					throw new \Wasm\Exception('Unknown global export');
				}
				return$this->read_global($this->global_exports[$name]);
			}
			public function set_global(string$name,mixed$value):void{
				if(!isset($this->global_exports[$name])){
					throw new \Wasm\Exception('Unknown global export');
				}
				$this->write_global($this->global_exports[$name],$value);
			}
			public function global(string$name):GlobalValue{
				$g=$this->globals[$this->global_exports[$name]??-1][0]??null;
				if(!$g instanceof GlobalValue){
					throw new \Wasm\Exception('Not an exported numeric global');
				}
				return$g;
			}
			public function function_signature(int$index):?array{
				return$this->signatures[$index]??null;
			}
			private function table_ref(int$v):?FunctionRef{
				return$v===-1?null:($v<0?($this->foreign_refs[$v]??throw new \Wasm\Exception('Invalid reference')):(($this->host_functions[$v]??null)instanceof FunctionRef?$this->host_functions[$v]:new FunctionRef($this,$v)));
			}
			private function local_ref(?FunctionRef$v):int{
				if($v===null){
					return-1;
				}
				if($v->owner===$this){
					return$v->index;
				}
				$owner=spl_object_id($v->owner);
				if(isset($this->foreign_ref_index[$owner][$v->index])){
					return$this->foreign_ref_index[$owner][$v->index];
				}
				if(count($this->foreign_refs)>=10000){
					throw new \Wasm\ResourceLimitException('Reference limit');
				}
				$k=-2-count($this->foreign_refs);
				$this->foreign_refs[$k]=$v;
				$this->foreign_ref_index[$owner][$v->index]=$k;
				return$k;
			}
			// Resolve and capacity-check the entire batch before changing the destination registry.
			private function translate_references(ModuleInstance$source,array$values,array$types):array{
				$refs=[];
				$pending=[];
				$remaining=10000-count($this->foreign_refs);
				foreach($types as$i=>$type){
					if($type!==0x70&&$type!==0x170&&($type<0x10000||!is_int($values[$i]))){
						continue;
					}
					$ref=$source->table_ref($values[$i]);
					$refs[$i]=$ref;
					if($ref===null||$ref->owner===$this){
						continue;
					}
					$owner=spl_object_id($ref->owner);
					$index=$ref->index;
					if(isset($this->foreign_ref_index[$owner][$index])||isset($pending[$owner][$index])){
						continue;
					}
					if($remaining--<=0){
						throw new \Wasm\ResourceLimitException('Reference limit');
					}
					$pending[$owner][$index]=true;
				}
				foreach($refs as$i=>$ref){
					$values[$i]=$this->local_ref($ref);
				}
				return$values;
			}
			private function read_global(int$index):mixed{
				$v=$this->globals[$index][0];
				return(in_array($this->globals[$index][2],[0x70,0x73],true)||($this->globals[$index][2]>=0x10000&&!$this->is_composite_global($this->globals[$index][2])))?$this->local_ref($v->get()):($v instanceof GlobalValue?$v->get():$v);
			}
			private function write_global(int$index,mixed$value):void{
				if(!isset($this->globals[$index])||!$this->globals[$index][1]){
					throw new \Wasm\Exception('Invalid or immutable global');
				}
				if(in_array($this->globals[$index][2],[0x70,0x73],true)||($this->globals[$index][2]>=0x10000&&!$this->is_composite_global($this->globals[$index][2]))){
					if(!is_int($value)||($value!==-1&&!isset($this->functions[$value])&&!isset($this->foreign_refs[$value]))){
						throw new \Wasm\Exception("Invalid function reference");
					}
					$this->globals[$index][0]->set($this->table_ref($value));
				}else{
					$this->globals[$index][0]->set($value);
				}
			}
			public function __construct(array$imports,Closure$compiled_factory,Closure$initialization,private int$max_memory_pages=512,private int$max_call_depth=256,private int$start_fuel=10000000,?\Wasm\ExecutionBudget$start_budget=null,?MemoryBudget$runtime_memory_budget=null,?TableBudget$runtime_table_budget=null){
				if(PHP_INT_SIZE!==8){
					throw new \Wasm\Exception('Requires 64-bit PHP');
				}
				$this->import_table_budget=$runtime_table_budget;
				[$start,$pending_data,$pending_elements]=$initialization->call($this,$imports,$runtime_memory_budget,$runtime_table_budget);
				$this->compiled=$compiled_factory->call($this);
				foreach($pending_elements as[$ti,$offset,$segment]){
					if($offset<0||$offset>count($this->tables[$ti])-count($segment)){
						throw new \Wasm\TableAccessException("Table bounds");
					}
					foreach($segment as$j=>$f){
						$this->tables[$ti][$offset+$j]=$f;
					}
				}
				foreach($pending_data as[$offset,$bytes,$mi]){
					$this->memory($mi)->write($offset,$bytes);
				}
				foreach($this->bodies as$i=>$_){
					if(!($this->compiled[$i+count($this->host_functions)]??null)instanceof Closure){
						throw new LogicException('Incomplete compiled functions');
					}
				}
				if($start!==null){
					$fuel=$this->start_fuel;
					if($start_budget!==null){
						$start_budget->begin();
						$fuel=min($fuel,$start_budget->fuel);
					}
					$this->execution_budget=$start_budget;
					$this->running=true;
					try{
						$this->run($start,[],$fuel,0);
						$start_budget?->checkpoint();
					}finally{
						$this->running=false;
						$this->execution_budget=null;
					}
				}
			}
			public function invoke(string$name,array$args=[],int$fuel=100000,?\Wasm\ExecutionBudget$budget=null):mixed{
				if(!isset($this->exports[$name])){
					throw new \Wasm\Exception('Unknown export');
				}
				if($this->running){
					throw new \Wasm\Exception('Reentrant invocation denied');
				}
				if($fuel<0){
					throw new \Wasm\ResourceLimitException('Fuel exhausted');
				}
				if($budget!==null){
					$budget->begin();
					$fuel=min($fuel,$budget->fuel);
				}
				$this->execution_budget=$budget;
				$this->running=true;
				try{
					$result=$this->run($this->exports[$name],array_values($args),$fuel,0);
					$budget?->checkpoint();
					return$result;
				}finally{
					$this->running=false;
					$this->execution_budget=null;
				}
			}
		}
		/** Explicit opt-in host callback with a temporary, shared-budget invocation capability. */
	}
}
namespace Wasm{
	use Closure;
	use Throwable;
	use RuntimeException;
	use LogicException;
	use InvalidArgumentException;
	use LengthException;
	use OutOfBoundsException;
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		final class ScopedHostCallback{
			public function __construct(private \Closure$callback){}
			public function __invoke(mixed...$args):mixed{
				return($this->callback)(...$args);
			}
		}
	}
}
namespace Wasm{
	if(!\defined('WASM2PHP_RUNTIME_ABI')){
		final class Module{
			public function __construct(private \Wasm\ModuleInstance$module,private int$fuel){}
			public function invoke(string$name,array$args=[],?int$fuel=null,?ExecutionBudget$budget=null):mixed{
				return$this->module->invoke($name,$args,min($this->fuel,$fuel??$budget?->fuel??$this->fuel),$budget);
			}
			public function function_name(int$index):string{
				return$this->module->function_name($index);
			}
			public function compiled_count():int{
				return$this->module->compiled_count();
			}
			public function link_exports():array{
				return$this->module->link_exports();
			}
			public function memory(int$index=0):\Wasm\Memory{
				return$this->module->memory($index);
			}
			public function global(string$name):\Wasm\GlobalValue{
				return$this->module->global($name);
			}
			public function get_global(string$name):mixed{
				return$this->module->get_global($name);
			}
			public function set_global(string$name,mixed$value):void{
				$this->module->set_global($name,$value);
			}
			public function inspect():array{
				return$this->module->inspect();
			}
			public function run_wasi(\Wasm\Wasi$wasi,?ExecutionBudget$budget=null):int{
				return$wasi->run($this->module,min($this->fuel,$budget?->fuel??$this->fuel),$budget);
			}
		}
	}
}
namespace Wasm{if(!\defined('WASM2PHP_RUNTIME_ABI')){
	final readonly class RuntimeConfig{
		public function __construct(
			public int$max_memory_pages=512,
			public int$max_table_elements=10000,
			public int$max_call_depth=256,
			public int$fuel=100000000,
			public int$start_fuel=10000000,
		){
			if($max_memory_pages<0||$max_memory_pages>1024||$max_table_elements<0||$max_call_depth<1||$fuel<0||$start_fuel<0){
				throw new \InvalidArgumentException('Invalid runtime limits');
			}
		}
	}
}}
namespace{if(!defined('WASM2PHP_RUNTIME_ABI')){
	define('WASM2PHP_RUNTIME_ABI','2');
}}
