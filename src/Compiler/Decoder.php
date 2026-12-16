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
final class Decoder{
	use ReferenceSubtyping;
	use Numeric;
	use Simd;
	public function __construct(private \Wasm\CompilerConfig$config,private array$types,private array$tables,private array$memories,private array$declared_refs,private array$elements,private array$element_types,private?int$data_count,private int&$decoded,private array$tags=[],private array$type_metadata=[]){}
	// Immutable-by-convention shared tuples; PHP arrays detach on mutation.
	private static array$operandless_ops=[];
	private static array$integer_ops=[];
	private const INTEGER_POOL_LIMIT=4096;
	private static function integer_tuple(int$op,int$arg):array{
		$key=$op.":".$arg;
		if(isset(self::$integer_ops[$key])){
			return self::$integer_ops[$key];
		}
		if(count(self::$integer_ops)>=self::INTEGER_POOL_LIMIT){
			return[$op,$arg];
		}
		return self::$integer_ops[$key]=[$op,$arg];
	}
	private function select_value_type(Reader$b):int{
		$t=$b->byte();
		if($t!==0x63&&$t!==0x64){
			return self::type($t);
		}
		$heap=$b->s33();
		if($heap>=0){
			if(!isset($this->types[$heap])){
				throw new ValidationException('Unknown select heap type');
			}
			return($t===0x64?0x10000:0x20000)+$heap;
		}
		if($heap<-128){
			throw new DecodeException('Invalid negative heap type');
		}
		return self::abstract_heap($heap,$t===0x64);
	}
	public function decode(Reader$b,int$depth,bool$allow_else):array{
		if($depth>$this->config->max_block_depth){
			throw new \Wasm\Compiler\ResourceLimitException('Block nesting limit');
		}
		$ops=[];
		$positions='';
		while(true){
			$offset=$b->position();
			$op=$b->byte();
			$arg=null;
			if($op===0x0b||($op===0x05&&$allow_else)){
				return[$ops,$op,$positions];
			}
			if(in_array($op,[2,3,4,0x1f],true)){
				// Block types are signed s33 LEBs, including padded encodings.
				$t=$b->s33();
				$params=[];
				if($t===-28||$t===-29){
					$heap=$b->s33();
					if($heap>=0){
						if(!isset($this->types[$heap])){
							throw new ValidationException('Unknown block heap type');
						}
						$results=[($t===-28?0x10000:0x20000)+$heap];
					}else{
						$results=[self::abstract_heap($heap,$t===-28)];
					}
				}elseif($t===-64){
					$results=[];
				}elseif(in_array($t,[-1,-2,-3,-4,-5,-16,-17,-18,-19,-20,-21,-22,-23,-15,-14,-13],true)){
					$results=[$t&127];
				}else{
					if($t<0){
						throw new DecodeException('Invalid block type');
					}
					if(!isset($this->types[$t])||isset($this->type_metadata[$t]['kind'])){
						throw new ValidationException('Unknown block type index');
					}[,,$params,$results]=$this->types[$t];
				}
				$catches=[];
				if($op===0x1f){
					$n=$b->count();
					for($i=0;$i<$n;$i++){
						$kind=$b->byte();
						if($kind>3){
							throw new DecodeException('Invalid catch kind');
						}
						$tag=$kind<2?$b->leb():null;
						if($tag!==null&&!isset($this->tags[$tag])){
							throw new ValidationException('Unknown catch tag');
						}
						$catches[]=[$kind,$tag,$b->leb()];
					}
				}
				[$body,$end,$body_positions]=$this->decode($b,$depth+1,$op===4);
				$other=[];
				$other_positions='';
				if($end===5){
					[$other,,$other_positions]=$this->decode($b,$depth+1,false);
				}
				$arg=[count($results),$body,$other,$results,$params,$body_positions,$other_positions,$catches];
			}elseif($op===8){
				$arg=$b->leb();
				if(!isset($this->tags[$arg])){
					throw new ValidationException("Unknown throw tag");
				}
			}elseif($op===10){
			}elseif(in_array($op,[0x20,0x21,0x22,0x23,0x24,0x10,0x12,0x14,0x15,0x0c,0x0d,0xd5,0xd6],true)){
				$arg=$b->leb();
			}elseif($op===0x11||$op===0x13){
				$arg=[$b->leb(),$b->leb()];
				if(isset($this->type_metadata[$arg[0]]['kind'])||!isset($this->types[$arg[0]],$this->tables[$arg[1]])||!in_array($this->tables[$arg[1]]->type,[0x70,0x170],true)&&$this->tables[$arg[1]]->type<0x10000){
					throw new \Wasm\Compiler\ValidationException("Invalid indirect call");
				}
			}elseif($op===0x0e){
				$n=$b->count();
				$arg=[];
				for($i=0;$i<=$n;$i++){
					$arg[]=$b->leb();
				}
			}elseif(in_array($op,[0x28,0x29,0x2a,0x2b,0x2c,0x2d,0x2e,0x2f,0x36,0x37,0x38,0x39,0x3a,0x3b,0x30,0x31,0x32,0x33,0x34,0x35,0x3c,0x3d,0x3e],true)){
				$align=$b->leb();
				if($align>=128){
					throw new DecodeException('Malformed memop flags');
				}
				$mi=0;
				if($align&64){
					$align^=64;
					$mi=$b->leb();
				}
				$arg=$b->u64();
				if(!($this->memories[$mi]->wide??false)&&($arg<0||$arg>0xffffffff)){
					throw new ValidationException('Memory offset out of range');
				}
				if($mi!==0){
					$arg=[$arg,$mi];
				}
				$max_align=match($op){
					0x29,0x2b,0x37,0x39=>3,0x28,0x2a,0x36,0x38,0x34,0x35,0x3e=>2,0x2e,0x2f,0x3b,0x32,0x33,0x3d=>1,default=>0,
				};
				if($align>$max_align||!isset($this->memories[$mi])){
					throw new \Wasm\Compiler\ValidationException('Invalid memory instruction');
				}
			}elseif($op===0x3f||$op===0x40){
				if(!isset($this->memories[$arg=$b->leb()])){
					throw new \Wasm\Compiler\ValidationException('Invalid memory index');
				}
			}elseif(in_array($op,[0x25,0x26],true)){
				$arg=$b->leb();
				if(!isset($this->tables[$arg])){
					throw new \Wasm\Compiler\ValidationException('Invalid table index');
				}
			}elseif($op===0xd0){
				if(($heap=$b->s33())>=0){
					if(!isset($this->types[$heap])){
						throw new ValidationException('Unknown heap type');
					}
					$arg=0x20000+$heap;
				}else{
					$arg=self::abstract_heap($heap);
				}
			}elseif($op===0xd2){
				$arg=$b->leb();
				if(!isset($this->declared_refs[$arg])){
					throw new \Wasm\Compiler\ValidationException('Undeclared function reference');
				}
			}elseif($op===0x1c){
				$n=$b->count();
				$types=[];
				for($i=0;$i<$n;$i++){
					$types[]=$this->select_value_type($b);
				}
				if($n!==1){
					throw new ValidationException("Invalid typed select");
				}
				$arg=$types[0];
			}elseif($op===0xd1||$op===0xd3||$op===0xd4){
			}elseif($op===0xfb){
				$arg=$b->leb();
				if($arg<=5){
					$t=$b->leb();
					if(($this->type_metadata[$t]['kind']??'')!=='struct'){
						throw new ValidationException('Expected struct type');
					}
					$field=$arg>=2?$b->leb():null;
					if($field!==null&&!isset($this->type_metadata[$t]['fields'][$field])){
						throw new ValidationException('Unknown struct field');
					}
					$arg=[$arg,$t,$field];
				}elseif($arg>=6&&$arg<=19){
					$t=$arg===15?null:$b->leb();
					if($t!==null&&($this->type_metadata[$t]['kind']??'')!=='array'){
						throw new ValidationException('Expected array type');
					}
					$n=in_array($arg,[8,9,10,17,18,19],true)?$b->leb():null;
					if(in_array($arg,[9,18],true)){
						if($this->data_count===null){
							throw new DecodeException("Data count section required");
						}
						if($n>=$this->data_count){
							throw new ValidationException("Invalid data index");
						}
					}
					if(in_array($arg,[10,19],true)){
						if(!array_key_exists($n,$this->elements)){
							throw new ValidationException("Invalid element index");
						}[$v]=$this->type_metadata[$t]["fields"][0];
						if(!$this->reference_subtype($this->element_types[$n],$v)){
							throw new ValidationException("Incompatible element segment");
						}
					}
					if($arg===8&&$n>10000){
						throw new ResourceLimitException('Array fixed limit');
					}
					if($arg===17&&($this->type_metadata[$n]['kind']??'')!=='array'){
						throw new ValidationException('Expected source array type');
					}
					$arg=[$arg,$t,$n];
				}elseif($arg>=20&&$arg<=23){
					$heap=$b->s33();
					$nullable=($arg&1)!==0;
					if($heap>=0){
						if(!isset($this->types[$heap])){
							throw new ValidationException("Unknown cast heap type");
						}
						$t=($nullable?0x20000:0x10000)+$heap;
					}else{
						$t=self::abstract_heap($heap,!$nullable);
					}
					$arg=[$arg,$t,null];
				}elseif($arg===24||$arg===25){
					$flags=$b->byte();
					if($flags>3){
						throw new DecodeException('Invalid cast flags');
					}
					$label=$b->leb();
					$refs=[];
					foreach([1,2]as$bit){
						$heap=$b->s33();
						$nullable=($flags&$bit)!==0;
						if($heap>=0){
							if(!isset($this->types[$heap])){
								throw new ValidationException('Unknown cast heap type');
							}
							$refs[]=($nullable?0x20000:0x10000)+$heap;
						}else{
							$refs[]=self::abstract_heap($heap,!$nullable);
						}
					}
					$arg=[$arg,$refs[1],$label,$refs[0]];
				}elseif(!in_array($arg,[26,27,28,29,30],true)){
					throw new DecodeException("Unsupported GC opcode");
				}
			}elseif($op===0xfc){
				$sub=$b->leb();
				$arg=$sub;
				if($sub>=8&&$sub<=17){
					$idx=$b->leb();
					$second=in_array($sub,[8,10,12,14],true)?$b->leb():null;
					if($sub===8||$sub===9){
						if($this->data_count===null){
							throw new DecodeException('Data count section required');
						}
						if($idx>=$this->data_count){
							throw new ValidationException('Invalid data index');
						}
						if($sub===8&&!isset($this->memories[$second])){
							throw new ValidationException('Invalid memory index');
						}
						$arg=$sub===8?[$sub,$idx,$second]:[$sub,$idx];
					}elseif($sub===10||$sub===11){
						$src=$second??$idx;
						if(!isset($this->memories[$idx],$this->memories[$src])){
							throw new ValidationException('Invalid memory index');
						}
						if($idx||$src||$this->memories[$idx]->wide){
							$arg=[$sub,$idx,$src];
						}
					}elseif($sub===12||$sub===13){
						if(!array_key_exists($idx,$this->elements)){
							throw new ValidationException('Invalid element index');
						}
						$arg=[$sub,$idx];
						if($sub===12){
							if(!isset($this->tables[$second])||!$this->reference_subtype($this->element_types[$idx],$this->tables[$second]->type)){
								throw new ValidationException('Invalid table index');
							}
							$arg[]=$second;
						}
					}else{
						if(!isset($this->tables[$idx])){
							throw new ValidationException('Invalid table index');
						}
						$arg=[$sub,$idx];
						if($sub===14){
							if(!isset($this->tables[$second])||!$this->reference_subtype($this->tables[$second]->type,$this->tables[$idx]->type)){
								throw new ValidationException('Invalid table index');
							}
							$arg[]=$second;
						}
					}
				}elseif($sub>=8){
					throw new DecodeException('Unknown bulk memory opcode');
				}
			}elseif($op===0xfd){
				$sub=$b->leb();
				if($sub===12){
					$arg=$b->take(16);
				}elseif($sub===13){
					$lanes=$b->take(16);
					for($i=0;$i<16;$i++){
						if(ord($lanes[$i])>=32){
							throw new \Wasm\Compiler\ValidationException('Invalid SIMD shuffle lane');
						}
					}
					$arg=[$sub,$lanes];
				}elseif($sub===14){
					$arg=[$sub];
				}elseif($sub>=15&&$sub<=34){
					[$n,$t,$kind]=self::simd_lane_info($sub);
					$arg=[$sub];
					if($kind!==0){
						$lane=$b->byte();
						if($lane>=16/$n){
							throw new \Wasm\Compiler\ValidationException('Invalid SIMD lane');
						}
						$arg[]=$lane;
					}
				}elseif(($sub>=256&&$sub<=275)||self::simd_conversion($sub)||self::simd_advanced_info($sub)!==null||self::simd_integer_info($sub)!==null||self::simd_float_info($sub)!==null||self::simd_compare_info($sub)!==null){
					$arg=[$sub];
				}else{
					$max=match($sub){
						0,11=>4,1,2,3,4,5,6,10,93=>3,7=>0,8=>1,9,92=>2,84,88=>0,85,89=>1,86,90=>2,87,91=>3,default=>throw new DecodeException("Unknown SIMD opcode"),
					};
					$align=$b->leb();
					if($align>=128){
						throw new DecodeException('Malformed memop flags');
					}
					$mi=0;
					if($align&64){
						$align^=64;
						$mi=$b->leb();
					}
					$offset=$b->u64();
					if($sub>=84&&$sub<=91){
						$lane=$b->byte();
					}
					if(!($this->memories[$mi]->wide??false)&&($offset<0||$offset>0xffffffff)){
						throw new ValidationException('Memory offset out of range');
					}
					if($align>$max||!isset($this->memories[$mi])){
						throw new \Wasm\Compiler\ValidationException('Invalid SIMD memory instruction');
					}
					$arg=[$sub,$offset,$mi];
					if($sub>=84&&$sub<=91){
						if($lane>=16/(1<<($sub%4))){
							throw new \Wasm\Compiler\ValidationException('Invalid SIMD lane');
						}
						$arg[]=$lane;
					}
				}
			}elseif($op===0x41){
				$arg=$b->leb(true);
			}elseif($op===0x42){
				$arg=$b->i64();
			}elseif($op===0x43||$op===0x44){
				$arg=($op===0x43?F32Bits::decode($b->take(4)):unpack('e',$b->take(8))[1]);
			}elseif($op===0x05||($op>=0xe0&&$op<=0xfa)||$op===0xff||($op>=0xc5&&$op<=0xcf)){
				throw new DecodeException('Illegal opcode');
			}elseif(!in_array($op,[0,1,0x0f,0x1a,0x1b],true)){
				self::numeric_signature($op);
			}
			$positions.=pack('V',$offset);
			$ops[]=$arg===null?(self::$operandless_ops[$op]??=[$op,null]):(is_int($arg)&&$arg>=-128&&$arg<=255?self::integer_tuple($op,$arg):[$op,$arg]);
			if(++$this->decoded>$this->config->max_decoded_instructions){
				throw new \Wasm\Compiler\ResourceLimitException('Code limit');
			}
		}
	}
}
