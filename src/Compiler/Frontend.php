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
final class Frontend{
	use ReferenceSubtyping;
	use Numeric;
	private?Memory$memory=null;
	private array$memories=[];
	private?MemoryBudget$memory_budget=null;
	private function budget():MemoryBudget{
		return$this->memory_budget??=new MemoryBudget($this->max_memory_pages);
	}
	private function add_memory(Memory$mem,bool$defined=false):void{
		if(count($this->memories)>=16||(!$defined&&!$this->budget()->reserve($mem->maximum()))){
			throw new \Wasm\Compiler\ResourceLimitException("Aggregate memory limit");
		}
		$this->memories[]=$mem;
		$this->memory??=$mem;
	}
	private array$tables=[];
	private array$table_max=[];
	private array$elements=[];
	private array$element_types=[];
	private array$declared_refs=[];
	public function memory(int$index=0):Memory{
		return$this->memories[$index]??throw new \Wasm\Compiler\Exception("No memory");
	}
	private int$structural_work=0;
	private function charge_structure(int$n):void{
		if($n>$this->max_structural_work-$this->structural_work){
			throw new \Wasm\Compiler\ResourceLimitException("Structural work limit");
		}
		$this->structural_work+=$n;
	}
	private int$type_count=0;
	private array$type_metadata=[];
	private int$type_group_start=0;
	public function type_metadata():array{
		return$this->type_metadata;
	}
	private array$tags=[];
	private array$tag_exports=[];
	private function read_tag(Reader$s,?int&$type=null):array{
		if($s->byte()!==0){
			throw new DecodeException("Invalid tag attribute");
		}
		$t=$s->leb();
		if(!isset($this->types[$t])||isset($this->type_metadata[$t]['kind'])||$this->types[$t][1]!==0){
			throw new ValidationException("Invalid tag signature");
		}
		$type=$t;
		return$this->types[$t][2];
	}
	private array$types=[];
	private array$functions=[];
	private array$exports=[];
	private array$bodies=[];
	private array$signatures=[];
	private array$host_functions=[];
	private array$globals=[];
	private array$global_exports=[];
	private array$export_names=[];
	private array$debug_function_names=[];
	private array$import_function_names=[];
	private array$export_function_names=[];
	private bool$debug_names_seen=false;
	/** Best-effort metadata; malformed optional payloads do not invalidate executable code. */
	private function read_debug_names(Reader$s):void{
		if($this->debug_names_seen){
			return;
		}
		$this->debug_names_seen=true;
		try{
			$names=[];
			$seen=false;
			$bytes=0;
			while(!$s->done()){
				$id=$s->byte();
				$sub=$s->slice($s->leb());
				if($id!==1){
					continue;
				}
				if($seen){
					return;
				}
				$seen=true;
				$n=$sub->count();
				$last=-1;
				for($i=0;$i<$n;$i++){
					$index=$sub->leb();
					$name=$sub->name();
					if($index<=$last){
						return;
					}
					$last=$index;
					$bytes+=strlen($name);
					if($bytes>262144){
						return;
					}
					if($name!==''&&strlen($name)<=1024){
						$names[$index]=$name;
					}
				}
				if(!$sub->done()){
					return;
				}
			}
			$this->debug_function_names=$names;
		}catch(\Wasm\Compiler\Exception$e){ /* optional metadata */
		}
	}
	public function function_name(int$index):string{
		if(!isset($this->functions[$index])){
			throw new \OutOfBoundsException('Invalid function index');
		}
		return$this->debug_function_names[$index]??$this->export_function_names[$index]??$this->import_function_names[$index]??('function#'.$index);
	}
	private int$imported_globals=0;
	private array$memory_exports=[];
	private array$table_exports=[];
	private int$decoded=0;
	private array$initialization_plan=[];
	private array$interpreter_plan=[];
	private?array$interpreter_expr=null;
	private?int$interpreter_start=null;
	private string$initializer_expression='';
	private static function php_literal(mixed$v):string{
		if(is_float($v)){
			return F32Bits::literal($v);
		}
		if(is_array($v)){
			$parts=[];
			foreach($v as$k=>$x){
				$parts[]=var_export($k,true).'=>'.self::php_literal($x);
			}
			return'['.implode(',',$parts).']';
		}
		if($v===null||is_bool($v)||is_int($v)||is_string($v)){
			return var_export($v,true);
		}
		throw new \LogicException('Unsupported compiler literal');
	}
	private function record_initialization(string$code):void{
		$this->initialization_plan[]=$code;
	}
	/** Trusted generated PHP only, never a guest-provided initialization plan. */
	public function export_initialization():string{
		return implode('',$this->initialization_plan);
	}
	private array$data_segments=[];
	private?int$data_count=null;
	private function read_global(int$index):mixed{
		$v=$this->globals[$index][0];
		return$v instanceof GlobalValue?$v->get():$v;
	}
	private function read_i32_expr(Reader$s):int{
		return$this->read_numeric_expr($s,0x7f);
	}
	private function read_value_type(Reader$s,bool$local=false):int{
		$t=$s->byte();
		if($t===0x63||$t===0x64){
			$heap=$s->s33();
			if($heap<-128){
				throw new DecodeException('Invalid negative heap type');
			}
			if($heap>=0&&!isset($this->types[$heap])&&$heap>=$this->type_count){
				throw new ValidationException('Unknown heap type');
			}
			if($heap>=0){
				return($t===0x64?0x10000:0x20000)+$heap;
			}
			return self::abstract_heap($heap,$t===0x64);
		}
		return self::type($t);
	}
	private function read_value_type_after_byte(int$t,Reader$s):int{
		if($t===0x63||$t===0x64){
			$heap=$s->s33();
			if($heap<-128){
				throw new DecodeException('Invalid negative heap type');
			}
			if($heap>=0){
				if(!isset($this->types[$heap])&&$heap>=$this->type_count){
					throw new ValidationException('Unknown heap type');
				}
				return($t===0x64?0x10000:0x20000)+$heap;
			}
			return self::abstract_heap($heap,$t===0x64);
		}
		return self::type($t);
	}
	private function read_function_type(int$form,Reader$s):void{
		$final=true;
		$parent=null;
		// A final subtype with no declared parents is the explicit spelling
		// of a bare composite type. Other subtype forms require nominal metadata.
		if($form===0x4f||$form===0x50){
			$final=$form===0x4f;
			$parents=$s->count();
			$this->charge_structure($parents);
			if($parents>1){
				throw new ValidationException('Multiple supertypes');
			}
			if($parents===1){
				$parent=$s->leb();
				if($parent>=count($this->types)){
					throw new ValidationException('Invalid supertype index');
				}
			}
			$form=$s->byte();
			if($parents!==0){
				if($this->type_metadata[$parent]['final']){
					throw new ValidationException('Cannot extend final type');
				}
			}
		}
		if($form===0x5f){
			$n=$s->count();
			$this->charge_structure($n);
			$fields=[];
			for($j=0;$j<$n;$j++){
				$t=$s->byte();
				if($t!==0x77&&$t!==0x78){
					$t=$this->read_value_type_after_byte($t,$s);
				}
				$m=$s->byte();
				if($m>1){
					throw new DecodeException('Malformed mutability');
				}
				$fields[]=[$t,$m];
			}
			$this->types[]=[0,0,[],[]];
			$this->type_metadata[]=['kind'=>'struct','fields'=>$fields,'final'=>$final,'supertype'=>$parent,'group_start'=>$this->type_group_start,'group_end'=>$this->type_count];
			return;
		}
		if($form!==0x60){
			if($form===0x5e){
				$t=$s->byte();
				if(!in_array($t,[0x77,0x78],true)){
					$t=$this->read_value_type_after_byte($t,$s);
				}
				$m=$s->byte();
				if($m>1){
					throw new DecodeException('Malformed mutability');
				}
				$this->charge_structure(1);
				$this->types[]=[0,0,[],[]];
				$this->type_metadata[]=['kind'=>'array','fields'=>[[$t,$m]],'final'=>$final,'supertype'=>$parent,'group_start'=>$this->type_group_start,'group_end'=>$this->type_count];
				return;
			}
			if($form>=0x80){
				throw new DecodeException('Malformed type form');
			}
			throw new Exception('Unsupported type');
		}
		$p=$s->count();
		$this->charge_structure($p);
		$pt=[];
		for($j=0;$j<$p;$j++){
			$pt[]=$this->read_value_type($s);
		}
		$q=$s->count();
		$this->charge_structure($q);
		$rt=[];
		for($j=0;$j<$q;$j++){
			$rt[]=$this->read_value_type($s);
		}
		$this->types[]=[$p,$q,$pt,$rt];
		$this->type_metadata[]=['final'=>$final,'supertype'=>$parent,'group_start'=>$this->type_group_start,'group_end'=>$this->type_count];
	}
	private function read_numeric_expr(Reader$s,int$type):mixed{
		$stack=[];
		$count=0;
		$instructions=[];
		$expressions=[];
		$expression_code=[];
		while(($op=$s->byte())!==0x0b){
			if(++$count>10000){
				throw new \Wasm\Compiler\ResourceLimitException('Constant expression instruction limit');
			}
			if($op===0x23){
				$i=$s->leb();
				if(!isset($this->globals[$i])||$this->globals[$i][1]||$this->globals[$i][2]!==$type){
					throw new \Wasm\Compiler\ValidationException('Invalid constant global');
				}
				$v=$this->read_global($i);
			}elseif($op===0xd0&&$type===0x6f&&$s->byte()===0x6f){
				$v=null;
			}elseif($op===0x41&&$type===0x7f){
				$v=$s->leb(true);
			}elseif($op===0x42&&$type===0x7e){
				$v=$s->i64();
			}elseif($op===0x43&&$type===0x7d){
				$v=F32Bits::decode($s->take(4));
			}elseif($op===0x44&&$type===0x7c){
				$v=unpack('e',$s->take(8))[1];
			}elseif($op===0xfd&&$type===0x7b&&$s->leb()===12){
				$v=$s->take(16);
			}elseif(($type===0x7f&&in_array($op,[0x6a,0x6b,0x6c],true))||($type===0x7e&&in_array($op,[0x7c,0x7d,0x7e],true))){
				if(count($stack)<2){
					throw new \Wasm\Compiler\ValidationException('Constant expression stack underflow');
				}
				$y=self::pop($stack);
				$x=self::pop($stack);
				$v=self::numeric($op,$x,$y);
			}else{
				throw new \Wasm\Compiler\ValidationException('Invalid numeric initializer');
			}
			$stack[]=$v;
			$instructions[]=[$op,$op===0x23?$i:$v];
			if($this->initialization_plan!==null){
				if($op===0x23){
					$expr='$this->read_global('.$i.')';
				}elseif(in_array($op,[0x6a,0x6b,0x6c,0x7c,0x7d,0x7e],true)){
					$ey=array_pop($expressions);
					$ex=array_pop($expressions);
					$expr='self::numeric('.$op.','.$ex.','.$ey.')';
				}else{
					$expr=self::php_literal($v);
				}
				$temp='$v'.$count;
				$expression_code[]=$temp.'='.$expr.';';
				$expressions[]=$temp;
			}
		}
		if(count($stack)!==1){
			throw new \Wasm\Compiler\ValidationException('Invalid constant expression');
		}
		if($this->initialization_plan!==null){
			$this->initializer_expression='(function(){'.implode('',$expression_code).'return '.$expressions[0].';})()';
		}
		$this->interpreter_expr=$instructions;
		return$stack[0];
	}
	private function read_gc_global_expr(Reader$s,int$type):mixed{
		$instructions=[];
		$stack=[];
		$code=[];
		$count=0;
		$pop=function(int$expected)use(&$stack){
			$v=array_pop($stack);
			if($v===null||!$this->reference_subtype($v[0],$expected)){
				throw new ValidationException('Invalid GC initializer operand');
			}
			return$v[1];
		};
		$default=fn($v)=>($v===0x70||$v===0x73||($v>=0x20000&&!isset($this->type_metadata[$v&0xffff]['kind'])))?'-1':(self::is_abstract_ref($v)||$v>=0x10000?'null':($v===0x7b?'str_repeat("\\0",16)':(in_array($v,[0x7c,0x7d],true)?'0.0':'0')));
		$storage=fn($v)=>in_array($v,[0x77,0x78],true)?0x7f:$v;
		$pack=fn($v,$e)=>in_array($v,[0x77,0x78],true)?'('.$e.'&'.($v===0x77?65535:255).')':'$this->gc_store('.$e.','.$v.')';
		while(($op=$s->byte())!==0x0b){
			if(++$count>10000){
				throw new ResourceLimitException('Constant expression instruction limit');
			}
			$arg=null;
			switch($op){
				case 0x41:$actual=0x7f;
					$expr=self::php_literal($arg=$s->leb(true));
					break;
				case 0x42:$actual=0x7e;
					$expr=self::php_literal($arg=$s->i64());
					break;
				case 0x43:$actual=0x7d;
					$expr=self::php_literal($arg=F32Bits::decode($s->take(4)));
					break;
				case 0x44:$actual=0x7c;
					$expr=self::php_literal($arg=unpack('e',$s->take(8))[1]);
					break;
				case 0xfd:if($s->leb()!==12){
					throw new ValidationException('Invalid vector initializer');
				}
					$actual=0x7b;
					$expr=self::php_literal($arg=$s->take(16));
					break;
				case 0xd0:$h=$s->s33();
					if($h>=0&&!isset($this->types[$h])){
						throw new ValidationException('Unknown heap type');
					}
					$actual=$h>=0?0x20000+$h:self::abstract_heap($h);
					$expr=($h===-16||$h===-13||($h>=0&&!isset($this->type_metadata[$h]['kind'])))?'-1':'null';
					$arg=$expr==='-1'?-1:null;
					break;
				case 0xd2:$i=$s->leb();
					if(!isset($this->functions[$i])){
						throw new ValidationException('Invalid function reference');
					}
					$this->declared_refs[$i]=true;
					$actual=0x10000+$this->functions[$i];
					$arg=$i;
					$expr=(string)$i;
					break;
				case 0x6a:case 0x6b:case 0x6c:case 0x7c:case 0x7d:case 0x7e:
					$actual=$op<=0x6c?0x7f:0x7e;
					$y=$pop($actual);
					$x=$pop($actual);
					$expr='self::numeric('.$op.','.$x.','.$y.')';
					break;
				case 0x23:$i=$s->leb();
					if(!isset($this->globals[$i])||$this->globals[$i][1]){
						throw new ValidationException('Invalid constant global');
					}
					$arg=$i;
					$actual=$this->globals[$i][2];
					$expr='$this->read_global('.$i.')';
					break;
				case 0xfb:
					$arg=$sub=$s->leb();
					if($sub===28){
						$actual=0x16c;
						$expr='new \\Wasm\\I31Ref('.$pop(0x7f).')';
						break;
					}
					if($sub===26||$sub===27){
						$v=end($stack);
						$e=$pop($sub===26?0x6f:0x6e);
						$actual=($sub===26?0x6e:0x6f)|(self::is_nonnull_ref($v[0])?0x100:0);
						$expr='$this->gc_convert('.$e.','.$sub.')';
						break;
					}
					if(!in_array($sub,[0,1,6,7,8],true)){
						throw new ValidationException('Invalid GC initializer opcode');
					}
					$t=$s->leb();
					$arg=[$sub,$t,null];
					$kind=$sub<=1?'struct':'array';
					if(($this->type_metadata[$t]['kind']??null)!==$kind){
						throw new ValidationException('Invalid composite initializer type');
					}
					$fields=$this->type_metadata[$t]['fields'];
					$actual=0x10000+$t;
					if($sub<=1){
						$args=[];
						foreach(array_reverse($fields,true)as$i=>[$v,$m]){
							if($sub===1&&self::is_nonnull_ref($v)){
								throw new ValidationException('Non-defaultable field');
							}
							$args[$i]=$pack($v,$sub===0?$pop($storage($v)):$default($v));
						}
						$expr='new \\Wasm\\StructRef(['.implode(',',array_reverse($args,true)).'],$this,'.$t.')';
					}else{
						[$v]=$fields[0];
						if($sub===8){
							$n=$s->leb();
							$arg[2]=$n;
							if($n>10000){
								throw new ResourceLimitException('Array fixed limit');
							}
							$args=[];
							for($i=0;$i<$n;$i++){
								$args[]=$pack($v,$pop($storage($v)));
							}
							$expr='new \\Wasm\\ArrayRef(['.implode(',',array_reverse($args)).'],$this,'.$t.')';
						}else{
							$n=$pop(0x7f);
							if($sub===7&&self::is_nonnull_ref($v)){
								throw new ValidationException('Non-defaultable element');
							}
							$e=$pack($v,$sub===6?$pop($storage($v)):$default($v));
							$expr='\\Wasm\\ArrayRef::allocate('.$n.','.$e.',$this,'.$t.')';
						}
					}
					break;
				default:throw new ValidationException('Invalid GC initializer');
			}
			$instructions[]=[$op,$arg];
			$temp='$v'.$count;
			$code[]=$temp.'='.$expr.';';
			$stack[]=[$actual,$temp];
		}
		if(count($stack)!==1||!$this->reference_subtype($stack[0][0],$type)){
			throw new ValidationException('Invalid GC initializer type or expression');
		}
		$this->interpreter_expr=$instructions;
		$this->initializer_expression='(function(){'.implode('',$code).'return '.$stack[0][1].';})()';
		return null;
	}
	private function read_ref_expr(Reader$s,int$type=0x70):?int{
		if((self::is_abstract_ref($type)&&in_array($type&255,[0x6a,0x6b,0x6c,0x6d,0x6e,0x71],true))||($type>=0x10000&&isset($this->type_metadata[$type&0xffff]['kind']))){
			return$this->read_gc_global_expr($s,$type);
		}
		$op=$s->byte();
		if($op===0xd0){
			$heap=$s->s33();
			$actual=match($heap){
				-16=>0x70,-17=>0x6f,default=>($heap<0?self::abstract_heap($heap):(isset($this->types[$heap])?0x20000+$heap:0)),
			};
			if(!$actual||!$this->reference_subtype($actual,$type)){
				throw new ValidationException('Reference initializer type mismatch');
			}
			$v=null;
		}elseif($op===0x23){
			$i=$s->leb();
			if(!isset($this->globals[$i])||$this->globals[$i][1]||!$this->reference_subtype($this->globals[$i][2],$type)){
				throw new ValidationException("Invalid constant global type mismatch");
			}
			$v=null;
		}elseif($op===0xd2){
			$v=$s->leb();
			if(!isset($this->functions[$v])){
				throw new ValidationException('Invalid function reference');
			}
			if(!$this->reference_subtype(0x10000+$this->functions[$v],$type)){
				throw new ValidationException('Reference initializer type mismatch');
			}
		}else{
			if($op===0xf3||$op===0xff){
				throw new DecodeException('Illegal opcode in reference initializer');
			}
			throw new ValidationException('Invalid reference initializer');
		}
		if(($end=$s->byte())!==0x0b){
			if($end===0xff||$end===0xf3){
				throw new DecodeException('Illegal opcode in reference initializer');
			}
			throw new ValidationException('Invalid reference expression');
		}
		$this->initializer_expression=$op===0x23?'$this->globals['.$i.'][0]->get()':($v===null?"null":'$this->table_ref('.$v.')');
		$this->interpreter_expr=[[$op,$op===0x23?$i:$v]];
		return$v;
	}
	private int$max_memory_pages=256;
	private int$max_structural_work=10000000;
	public function __construct(string$data,private \Wasm\CompilerConfig$config=new \Wasm\CompilerConfig()){
		$this->max_structural_work=$config->max_structural_work;
		if(PHP_INT_SIZE!==8){
			throw new \Wasm\Compiler\Exception('Requires 64-bit PHP');
		}
		if(strlen($data)>$config->max_input_bytes){
			throw new \Wasm\Compiler\ResourceLimitException('module size limit');
		}
		$runtime_memory_budget=null;
		$runtime_table_budget=null;
		$r=new Reader($data,0,null,$config->max_vector_length);
		if($r->take(8)!=="\0asm\1\0\0\0"){
			throw new \Wasm\Compiler\DecodeException('Invalid WASM header');
		}
		$last=0;
		$start=null;
		$total_locals=0;
		$pending_data=[];
		while(!$r->done()){
			$this->charge_structure(1);
			$id=$r->byte();
			$s=$r->slice($r->leb());
			if($id===0){
				if($s->name()==='name'){
					$this->read_debug_names($s);
				}
				continue;
			}
			if(!in_array($id,[1,2,3,4,5,6,7,8,9,10,11,12,13],true)){
				throw($id===13?new \Wasm\Compiler\Exception("Unsupported section $id"):new \Wasm\Compiler\DecodeException("Unknown section $id"));
			}
			$rank=match($id){
				13=>6,12=>11,10=>12,11=>13,default=>$id>=6?$id+1:$id,
			};
			if($rank<=$last){
				throw new \Wasm\Compiler\DecodeException('Section order');
			}
			$last=$rank;
			if($id===12){
				$this->data_count=$s->count();
				if(!$s->done()){
					throw new \Wasm\Compiler\DecodeException('Malformed data count');
				}
				continue;
			}
			if($id===8){
				$start=$s->leb();
				if(!$s->done()){
					throw new \Wasm\Compiler\DecodeException("Malformed start");
				}
				continue;
			}
			$n=$s->count();
			if($id===1){
				$this->type_count=0;
			}
			$this->charge_structure($n);
			for($i=0;$i<$n;$i++){
				switch($id){
					case 1:
						$form=$s->byte();
						$recursive=$form===0x4e;
						$group=$recursive?$s->count():1;
						$this->type_group_start=count($this->types);
						$this->type_count=$this->type_group_start+$group;
						if($this->type_count>65536){
							throw new ResourceLimitException("Type index representation limit");
						}
						if($form===0x4e){
							$this->charge_structure($group);
						}
						for($member=0;$member<$group;$member++){
							if($recursive){
								$form=$s->byte();
							}
							$this->read_function_type($form,$s);
						}
						for($k=$this->type_group_start;$k<$this->type_count;$k++){
							$parent=$this->type_metadata[$k]['supertype'];
							[$p,$q,$pt,$rt]=$this->types[$k];
							if($parent!==null){
								$child=$this->type_metadata[$k];
								$base=$this->type_metadata[$parent];
								if(($child['kind']??'func')!==($base['kind']??'func')){
									throw new ValidationException('Incompatible supertype kind');
								}
								if(isset($child['kind'])){
									if(count($child['fields'])<count($base['fields'])){
										throw new ValidationException('Missing inherited fields');
									}
									foreach($base['fields']as$slot=>[$bt,$bm]){
										[$ct,$cm]=$child['fields'][$slot];
										if($cm!==$bm||!$this->reference_subtype($ct,$bt)||($bm&&!$this->reference_subtype($bt,$ct))){
											throw new ValidationException('Invalid composite subtype field');
										}
									}
									continue;
								}
								if(isset($this->type_metadata[$parent]['kind'])){
									throw new ValidationException('Invalid function supertype');
								}
								[$pp,$pq,$ppt,$prt]=$this->types[$parent];
								if($p!==$pp||$q!==$pq){
									throw new ValidationException('Invalid function subtype arity');
								}
								foreach($pt as$slot=>$t){
									if(!$this->reference_subtype($ppt[$slot],$t)){
										throw new ValidationException('Invalid function subtype parameter');
									}
								}
								foreach($rt as$slot=>$t){
									if(!$this->reference_subtype($t,$prt[$slot])){
										throw new ValidationException('Invalid function subtype result');
									}
								}
							}
						}
						break;
					case 2:
						$mod=$s->name();
						$name=$s->name();
						if($mod==='wasi_snapshot_preview1'){
							$this->requires_wasi=true;
						}
						$kind=$s->byte();
						if($kind===4){
							$sig=$this->read_tag($s,$tagType);
							$this->tags[]=$sig;
							$this->interpreter_plan[]=["tag_import",$mod,$name,$tagType,$sig];
							$this->record_initialization('$tag=$imports['.self::php_literal($mod).']['.self::php_literal($name).']??null; if(!$tag instanceof \\Wasm\\Tag || !$tag->matches_import($this,'.$tagType.','.self::php_literal($sig).'))throw new \\Wasm\\LinkingException("Incompatible tag import"); $this->tags[]=$tag;');
							break;
						}
						if($kind===1){
							if(count($this->tables)>=16){
								throw new \Wasm\Compiler\Exception('Table limit');
							}
							$tt=$this->read_value_type($s);
							if(!self::is_abstract_ref($tt)&&$tt<0x10000){
								throw new ValidationException('Invalid table reference type');
							}
							$flags=$s->byte();
							if(!in_array($flags,[0,1,4,5],true)){
								throw new DecodeException('Malformed table limits flags');
							}
							$wide=(bool)($flags&4);
							$min=$s->u64();
							$max=($flags&1)?$s->u64():($wide?-1:0xffffffff);
							if(!$wide&&($min<0||$max<0||$min>0xffffffff||$max>0xffffffff)){
								throw new ValidationException('Invalid table size');
							}
							if(($min<0)==($max<0)?$min>$max:$min<0){
								throw new ValidationException('Invalid table limits');
							}
							if($min<0||$min>10000){
								throw new ResourceLimitException('Table limit');
							}
							$max=$max<0?PHP_INT_MAX:$max;
							$table=new Table(0,0,$tt,null,$wide);
							if($min>$max){
								throw new \Wasm\Compiler\ValidationException('Invalid table limits');
							}
							$this->tables[]=$table;
							$this->table_max[]=$table->maximum;
							$this->interpreter_plan[]=["table_import",$mod,$name,$tt,$min,$max,$wide];
							$this->record_initialization('$table=$imports['.self::php_literal($mod).']['.self::php_literal($name).']??null; if(!$table instanceof Table || !$table->matches_import_type('.$tt.','.self::php_literal($tt>=0x10000?$this->types[$tt&0xffff]:null).',$this) || $table->wide!=='.self::php_literal($wide).' || count($table)<'.$min.' || $table->maximum>'.$max.')throw new \Wasm\LinkingException("Incompatible table import"); $table->attach_budget($runtime_table_budget); $this->tables[]=$table; $this->table_max[]=$table->maximum;');
							break;
						}
						if($kind===2){
							$flags=$s->byte();
							if($flags>7){
								throw new \Wasm\Compiler\DecodeException("Malformed memory limits flags");
							}
							if(($flags&2)&&!($flags&1)){
								throw new DecodeException('Shared memory requires maximum');
							}
							$limit=($flags&4)?(1<<48):65536;
							$min=$s->u64();
							$max=($flags&1)?$s->u64():$limit;
							if($min<0||$max<0||$max>$limit||$min>$max){
								throw new ValidationException('Invalid memory limits');
							}
							if($flags&2){
								throw new Exception('Unsupported shared memory');
							}
							$wide=(bool)($flags&4);
							$mem=new Memory(0,0,null,null,$wide);
							if(!$mem instanceof Memory){
								throw new \Wasm\Compiler\LinkingException("Missing memory import: ".$mod.".".$name);
							}
							$this->interpreter_plan[]=["memory_import",$mod,$name,$min,$max,$wide];
							$this->add_memory($mem);
							$this->record_initialization('$mem=$imports['.self::php_literal($mod).']['.self::php_literal($name).']??null; if(!$mem instanceof Memory || $mem->wide!=='.self::php_literal($wide).' || $mem->size()<'.$min.' || $mem->declared_maximum()>'.$max.')throw new \Wasm\LinkingException("Incompatible memory import"); $this->add_memory($mem);');
							break;
						}
						if($kind===3){
							$t=$this->read_value_type($s);
							$mut=$s->byte();
							if($t<0x10000&&!in_array($t,[0x7f,0x7e,0x7d,0x7c,0x7b,0x70,0x6f,0x170,0x16f,0x6a,0x6b,0x6c,0x6d,0x6e,0x71,0x69,0x72,0x73,0x74,0x16a,0x16b,0x16c,0x16d,0x16e],true)){
								throw new \Wasm\Compiler\DecodeException('Unsupported global import type');
							}
							if($mut>1){
								throw new \Wasm\Compiler\DecodeException('Invalid global mutability');
							}
							$g=$t>=0x10000||$t===0x170||$t===0x16f||in_array($t&255,[0x6a,0x6b,0x6c,0x6d,0x6e,0x71],true)?null:new GlobalValue(match($t){
								0x70,0x6f=>null,0x7b=>str_repeat("\0",16),default=>0,
							},(bool)$mut,$t);
							$signature=$t>=0x10000?$this->types[$t&0xffff]:null;
							$this->interpreter_plan[]=["global_import",$mod,$name,$t,(bool)$mut,$signature];
							$this->globals[]=[$g,(bool)$mut,$t];
							$this->imported_globals++;
							$this->record_initialization('$g=$imports['.self::php_literal($mod).']['.self::php_literal($name).']??null; if(!$g instanceof GlobalValue || !$g->matches_import('.$t.','.self::php_literal((bool)$mut).','.self::php_literal($signature).',$this))throw new \Wasm\LinkingException("Incompatible global import"); $this->globals[]=[$g,'.self::php_literal((bool)$mut).','.$t.']; $this->imported_globals++;');
							break;
						}
						if($kind>4){
							throw new \Wasm\Compiler\DecodeException("Unknown import kind");
						}
						if($kind!==0){
							throw new \Wasm\Compiler\Exception("Unsupported import kind");
						}
						$type=$s->leb();
						if(!isset($this->types[$type])||isset($this->type_metadata[$type]['kind'])){
							throw new \Wasm\Compiler\ValidationException('Invalid import type');
						}
						$target=static function(){
							throw new LogicException("Validation placeholder");
						};
						$this->import_function_names[count($this->functions)]=$mod.'.'.$name;
						$this->host_functions[count($this->functions)]=$target;
						$this->interpreter_plan[]=["function",$mod,$name,$type];
						$this->functions[]=$type;
						$this->record_initialization('$target=$imports['.self::php_literal($mod).']['.self::php_literal($name).']??null; if(!is_callable($target) && !$target instanceof FunctionRef)throw new \Wasm\LinkingException("Missing function import"); if($target instanceof FunctionRef && !$this->matches_function($target,'.$type.'))throw new \Wasm\LinkingException("Linked function signature mismatch"); $this->host_functions[]=$target;');
						break;
					case 13:
						$sig=$this->read_tag($s,$tagType);
						$this->tags[]=$sig;
						$this->interpreter_plan[]=["tag",$tagType,$sig];
						$this->record_initialization('$this->tags[]=new \\Wasm\\Tag('.self::php_literal($sig).',$this,'.$tagType.');');
						break;
					case 6:
						$t=$this->read_value_type($s);
						if($t<0x10000&&!in_array($t,[0x7f,0x7e,0x7d,0x7c,0x7b,0x70,0x6f,0x170,0x6a,0x6b,0x6c,0x6d,0x6e,0x71,0x69,0x72,0x73,0x74,0x16a,0x16b,0x16c,0x16d,0x16e],true)){
							throw new \Wasm\Compiler\Exception('Unsupported global type');
						}
						$mut=$s->byte();
						if($mut>1){
							throw new \Wasm\Compiler\DecodeException('Invalid global mutability');
						}
						if($t>=0x10000&&isset($this->type_metadata[$t&0xffff]['kind'])){
							$value=$this->read_gc_global_expr($s,$t);
						}elseif($t===0x70||$t===0x170||$t>=0x10000){
							$value=$this->read_ref_expr($s,$t);
							if($value!==null){
								$this->declared_refs[$value]=true;
							}
							$value=$value??-1;
						}elseif(in_array($t,[0x6a,0x6b,0x6c,0x6d,0x6e,0x71,0x16a,0x16b,0x16c,0x16d,0x16e],true)){
							$value=$this->read_gc_global_expr($s,$t);
						}elseif($t===0x6f){
							$value=$this->read_gc_global_expr($s,$t);
						}elseif(in_array($t,[0x69,0x72,0x73,0x74],true)){
							$this->read_ref_expr($s,$t);
							$value=new GlobalValue(null,(bool)$mut,$t);
						}else{
							$value=new GlobalValue($this->read_numeric_expr($s,$t),(bool)$mut,$t);
						}
						$this->interpreter_plan[]=["global",$t,(bool)$mut,$this->interpreter_expr];
						$this->globals[]=[$value,(bool)$mut,$t];{$m=self::php_literal((bool)$mut);
							$v=$t===0x70?'new GlobalValue('.$this->initializer_expression.','.$m.',0x70)':'new GlobalValue('.$this->initializer_expression.','.$m.','.$t.($t>=0x10000?','.self::php_literal($this->types[$t&0xffff]).',$this':'').')';
							$this->record_initialization('$this->globals[]=['.$v.','.$m.','.$t.'];');}
						break;
					case 3:$type=$s->leb();
						if(!isset($this->types[$type])||isset($this->type_metadata[$type]['kind'])){
							throw new ValidationException('Invalid function type index');
						}
						$this->functions[]=$type;
						break;
					case 4:
						$tt=$s->byte();
						$explicit_init=$tt===0x40;
						if($explicit_init){
							if($s->byte()!==0){
								throw new DecodeException('Malformed table initializer prefix');
							}
							$tt=$s->byte();
						}
						if(count($this->tables)>=16){
							throw new ResourceLimitException('Table limit');
						}
						$tt=$this->read_value_type_after_byte($tt,$s);
						if(!self::is_abstract_ref($tt)&&$tt<0x10000){
							throw new ValidationException('Invalid table reference type');
						}
						$flags=$s->byte();
						if(!in_array($flags,[0,1,4,5],true)){
							throw new DecodeException('Malformed table limits flags');
						}
						$wide=(bool)($flags&4);
						$min=$s->u64();
						$max=($flags&1)?$s->u64():($wide?-1:0xffffffff);
						if(!$wide&&($min<0||$max<0||$min>0xffffffff||$max>0xffffffff)){
							throw new ValidationException('Invalid table size');
						}
						if(($min<0)==($max<0)?$min>$max:$min<0){
							throw new ValidationException('Invalid table limits');
						}
						$max=$max<0?PHP_INT_MAX:$max;
						if($flags===1&&$min>$max){
							throw new \Wasm\Compiler\ValidationException('Invalid table limits');
						}
						$init='null';
						if(!$explicit_init&&self::is_nonnull_ref($tt)){
							throw new ValidationException('Table initializer type mismatch');
						}
						if($explicit_init){
							$ref=$this->read_ref_expr($s,$tt);
							if($ref!==null){
								$this->declared_refs[$ref]=true;
							}
							$init=$this->initializer_expression;
						}
						$this->interpreter_plan[]=["table",$tt,$min,min($max,10000),$wide,$explicit_init?$this->interpreter_expr:[[0xd0,null]]];
						$this->table_max[]=min($max,10000);
						$this->tables[]=new Table(0,min($max,10000),$tt,$runtime_table_budget,$wide);
						$this->record_initialization(($min<0||$min>10000?'throw new \\Wasm\\ResourceLimitException("Table limit");':'').'$this->table_max[]='.min($max,10000).'; $this->tables[]=new Table('.$min.','.min($max,10000).','.$tt.',$runtime_table_budget,'.self::php_literal($wide).','.self::php_literal($tt>=0x10000?$this->types[$tt&0xffff]:null).',$this);'.($explicit_init?'$table=$this->tables[count($this->tables)-1]; $value='.$init.'; for($j=0;$j<count($table);$j++) $table[$j]=$value;':''));
						break;
					case 9:
						$mode=$s->leb();
						if($mode>7){
							throw new DecodeException('Malformed element segment flags');
						}
						$kind=$mode&3;
						$expr=$mode>=4;
						$active=($kind===0||$kind===2);
						$offset=0;
						if($active){
							$ti=$kind===2?$s->leb():0;
							if(!isset($this->tables[$ti])){
								throw new \Wasm\Compiler\ValidationException('Invalid element table');
							}
							$offset=$this->read_numeric_expr($s,$this->tables[$ti]->wide?0x7e:0x7f);
							$offset_expr=$this->initializer_expression;
							$offset_plan=$this->interpreter_expr;
						}
						$et=$expr?0x70:0x170;
						if($kind!==0){
							$tag=$s->byte();
							if($expr){
								$et=$this->read_value_type_after_byte($tag,$s);
								if(!self::is_abstract_ref($et)&&$et<0x10000){
									throw new \Wasm\Compiler\DecodeException('Malformed element reference type');
								}
							}elseif($tag!==0){
								throw new \Wasm\Compiler\DecodeException('Malformed element kind');
							}
						}
						$len=$s->count();
						$this->charge_structure($len);
						$segment=[];
						$segment_expr=[];
						$segment_plan=[];
						for($j=0;$j<$len;$j++){
							if($et===0x6f){
								$segment[]=$this->read_ref_expr($s,0x6f);
								$segment_expr[]=$this->initializer_expression;
								$segment_plan[]=$this->interpreter_expr;
								continue;
							}
							$f=$expr?$this->read_ref_expr($s,$et):$s->leb();
							if($f!==null){
								if(!isset($this->functions[$f])){
									throw new \Wasm\Compiler\ValidationException('Invalid element function');
								}
								$this->declared_refs[$f]=true;
							}
							$segment[]=$f;
							$segment_plan[]=$expr?$this->interpreter_expr:[[0xd2,$f]];
							$segment_expr[]=$expr?$this->initializer_expression:($f===null?"null":'$this->table_ref('.$f.')');
						}
						if($active){
							if(!$this->reference_subtype($et,$this->tables[$ti]->type)){
								throw new \Wasm\Compiler\ValidationException('Element table type mismatch');
							}
						}
						$this->interpreter_plan[]=["element",$kind,$active?$ti:null,$active?$offset_plan:null,$segment_plan];
						$this->element_types[]=$et;
						$this->elements[]=$kind===1?$segment:[];{$expr='['.implode(',',$segment_expr).']';
							if($active){
								$this->record_initialization('$offset=('.$offset_expr.')'.($this->tables[$ti]->wide?'':'&0xffffffff').'; $pending_elements[]=['.$ti.',$offset,'.$expr.'];');
							}
							$this->record_initialization('$this->elements[]='.($kind===1?$expr:'[]').';');}
						break;
					case 5:
						$flags=$s->byte();
						if($flags>7){
							throw new \Wasm\Compiler\DecodeException('Malformed memory limits flags');
						}
						if(($flags&2)&&!($flags&1)){
							throw new DecodeException('Shared memory requires maximum');
						}
						$limit=($flags&4)?(1<<48):65536;
						$min=$s->u64();
						$max=($flags&1)?$s->u64():$limit;
						if($min<0||$max<0||$max>$limit||$min>$max){
							throw new ValidationException('Invalid memory limits');
						}
						if($flags&2){
							throw new Exception('Unsupported shared memory');
						}
						$wide=(bool)($flags&4);
						$this->interpreter_plan[]=["memory",$min,$max,$wide];
						$this->add_memory(new Memory(0,0,$this->budget(),$runtime_memory_budget,$wide),true);
						$this->record_initialization('$this->add_memory(new Memory('.$min.',min('.$max.',$this->max_memory_pages),$this->budget(),$runtime_memory_budget,'.self::php_literal($wide).','.$max.'),true);');
						break;
					case 11:
						$mode=$s->leb();
						if($mode===1){
							$this->data_segments[]=$s->take($s->leb());
							$this->interpreter_plan[]=["passive",end($this->data_segments)];
							$this->record_initialization('$this->data_segments[]='.self::php_literal(end($this->data_segments)).';');
							break;
						}
						if($mode!==0&&$mode!==2){
							throw new DecodeException('Malformed data segment flags');
						}
						$mi=$mode===2?$s->leb():0;
						if(!isset($this->memories[$mi])){
							throw new \Wasm\Compiler\ValidationException('Invalid memory index');
						}
						$wide=$this->memories[$mi]->wide;
						$offset=$this->read_numeric_expr($s,$wide?0x7e:0x7f);
						$pending_data[]=[$offset,$s->take($s->leb()),$mi];
						$this->data_segments[]='';
						$this->interpreter_plan[]=["data",$this->interpreter_expr,end($pending_data)[1],$mi,$wide];
						$this->record_initialization('$pending_data[]=[('.$this->initializer_expression.')'.($wide?'':'&0xffffffff').','.self::php_literal(end($pending_data)[1]).','.$mi.']; $this->data_segments[]="";');
						break;
					case 7:
						$name=$s->name();
						$kind=$s->byte();
						$index=$s->leb();
						if(isset($this->export_names[$name])){
							throw new \Wasm\Compiler\ValidationException('Duplicate export');
						}
						$this->export_names[$name]=true;
						if($kind===2){
							if(!isset($this->memories[$index])){
								throw new \Wasm\Compiler\ValidationException('Invalid memory export');
							}
							$this->memory_exports[$name]=$index;
						}elseif($kind===3){
							if(!isset($this->globals[$index])){
								throw new \Wasm\Compiler\ValidationException('Invalid global export');
							}
							$this->global_exports[$name]=$index;
						}elseif($kind===1){
							if(!isset($this->tables[$index])){
								throw new \Wasm\Compiler\ValidationException("Invalid table export");
							}
							$this->table_exports[$name]=$index;
						}elseif($kind===4){
							if(!isset($this->tags[$index])){
								throw new ValidationException("Invalid tag export");
							}
							$this->tag_exports[$name]=$index;
						}elseif($kind===0){
							$this->exports[$name]=$index;
							$this->declared_refs[$index]=true;
						}else{
							throw($kind>4?new \Wasm\Compiler\DecodeException('Unknown export kind'):new \Wasm\Compiler\Exception('Unsupported export'));
						}
						break;
					case 10:
						$b=$s->slice($s->leb());
						$locals=[];
						$local_types=[];
						$groups=$b->count();
						$this->charge_structure($groups);
						// Validate the full local declaration vector before applying allocation quotas.
						$declarations=[];
						$declared=0;
						for($j=0;$j<$groups;$j++){
							$nlocal=$b->leb();
							$t=$this->read_value_type($b,true);
							$declared+=$nlocal;
							if($declared>0xffffffff){
								throw new \Wasm\Compiler\DecodeException("Too many locals");
							}
							$declarations[]=[$nlocal,$t];
						}
						foreach($declarations as[$nlocal,$t]){
							if($nlocal>10000){
								throw new \Wasm\Compiler\ResourceLimitException("Vector limit");
							}
							if(count($locals)+$nlocal>$this->config->max_function_locals){
								throw new \Wasm\Compiler\ResourceLimitException("Local limit");
							}
							$total_locals+=$nlocal;
							if($total_locals>$this->config->max_module_locals){
								throw new \Wasm\Compiler\ResourceLimitException("Module local limit");
							}
							$default=($t>=0x20000)?(in_array($this->type_metadata[$t&0xffff]['kind']??'',['struct','array'],true)?null:-1):(($t>=0x10000||(self::is_abstract_ref($t)&&$t!==0x70&&$t!==0x170))?null:($t===0x70?-1:($t===0x7b?str_repeat("\0",16):($t<=0x7d?0.0:0))));
							for($k=0;$k<$nlocal;$k++){
								$local_types[]=$t;
								$locals[]=$default;
							}
						}
						[$ops,,$positions]=(new Decoder($this->config,$this->types,$this->tables,$this->memories,$this->declared_refs,$this->elements,$this->element_types,$this->data_count,$this->decoded,$this->tags,$this->type_metadata))->decode($b,0,false);
						if(!$b->done()){
							throw new \Wasm\Compiler\DecodeException('Trailing function bytes');
						}
						$this->bodies[]=[$locals,$ops,$local_types,$positions];
						break;
					default:throw new \Wasm\Compiler\Exception("Unsupported section $id");
				}
			}
			if(!in_array($id,[1,2,3,4,5,6,7,9,10,11,13],true)||!$s->done()){
				throw new \Wasm\Compiler\DecodeException('Unsupported or malformed section');
			}
		}
		if($this->data_count!==null&&$this->data_count!==count($this->data_segments)){
			throw new \Wasm\Compiler\DecodeException("Data count mismatch");
		}
		if(count($this->functions)!==count($this->bodies)+count($this->host_functions)){
			throw new \Wasm\Compiler\DecodeException('Function/code mismatch');
		}
		foreach($this->functions as$t){
			if(!isset($this->types[$t])){
				throw new \Wasm\Compiler\ValidationException('Invalid type index');
			}
			$this->signatures[]=$this->types[$t];
		}
		foreach($this->exports as$name=>$f){
			if(!isset($this->functions[$f])){
				throw new \Wasm\Compiler\ValidationException('Invalid export index');
			}
			$this->export_function_names[$f]??=(string)$name;
		}
		$this->debug_function_names=array_intersect_key($this->debug_function_names,$this->functions);
		foreach($this->bodies as$i=>[$locals,$ops,$local_types]){
			[,,$params,$result]=$this->signatures[$i+count($this->host_functions)];
			$this->charge_structure(count($locals)+count($params));
			(new Validator($this->globals,$this->signatures,$this->types,$this->tables,$this->charge_structure(...),$this->memories,$this->tags,$this->functions,$this->type_metadata))->validate($ops,array_merge($params,$local_types),[],[$result],$result,[],array_fill_keys(array_keys($params),true));
		}
		if($start!==null&&(!isset($this->signatures[$start])||$this->signatures[$start][0]!==0||$this->signatures[$start][1]!==0)){
			throw new \Wasm\Compiler\ValidationException("Invalid start signature");
		}{
			$prefix=[];
			foreach(['types','type_metadata','functions','signatures','exports','memory_exports','table_exports','global_exports','tag_exports','export_names','debug_function_names','import_function_names','export_function_names','declared_refs','element_types','data_count','decoded']as$field){
				$prefix[]='$this->'.$field.'='.self::php_literal($this->$field).';';
			}
			$prefix[]='$this->bodies='.self::php_literal(array_map(static fn($b)=>[$b[0],[],$b[2],''],$this->bodies)).';';
			$prefix[]='$pending_data=[]; $pending_elements=[];';
			$this->interpreter_start=$start;
			$this->initialization_plan=array_merge($prefix,$this->initialization_plan,['return ['.self::php_literal($start).',$pending_data,$pending_elements];']);
		}
	}
	public function instantiate_interpreted(array$imports,?\Wasm\ExecutionBudget$budget,?\Wasm\RuntimeConfig$config):\Wasm\Module{
		// Fail closed until structured initialization supports all declaration kinds.
		if(count($this->initialization_plan)!==count($this->interpreter_plan)+20+count(array_filter($this->interpreter_plan,static fn($p)=>$p[0]==="element"&&in_array($p[1],[0,2],true)))){
			throw new \Wasm\Exception('Unsupported interpreted initialization');
		}
		$fields=[];
		foreach(['types','type_metadata','functions','signatures','exports','memory_exports','table_exports','global_exports','tag_exports','export_names','debug_function_names','import_function_names','export_function_names','declared_refs','element_types','data_count','decoded','bodies']as$field){
			$fields[$field]=$this->$field;
		}
		if($this->requires_wasi()){
			require_once __DIR__.'/../Runtime/wasi.php';
		}
		return \Wasm\Interpreter\Interpreter::instantiate($fields,$this->interpreter_plan,$this->interpreter_start,$imports,$budget,$config);
	}
	private bool$requires_wasi=false;
	public function requires_wasi():bool{
		return$this->requires_wasi;
	}
	public function export_sources():array{
		$out=[];
		$emitter=new Emitter($this->type_metadata);
		foreach($this->bodies as$i=>[$locals,$ops,$types,$positions]){
			$f=$i+count($this->host_functions);
			$source=$emitter->compile_control($ops,$this->signatures[$f][1],$positions);
			if($source===null){
				throw new LogicException("Cannot transpile function ".$f);
			}
			$out[$f]=$source;
		}
		return$out;
	}
}
