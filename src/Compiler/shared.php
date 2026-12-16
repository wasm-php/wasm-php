<?php
declare(strict_types=1);
namespace Wasm\Compiler;
require_once __DIR__.'/../Runtime/runtime.php';
class_alias(\Wasm\ArithmeticTrapException::class,__NAMESPACE__.'\\ArithmeticTrapException');
class_alias(\Wasm\ValidationException::class,__NAMESPACE__.'\\ValidationException');
class_alias(\Wasm\TableAccessException::class,__NAMESPACE__.'\\TableAccessException');
class_alias(\Wasm\Exception::class,__NAMESPACE__.'\\Exception');
class_alias(\Wasm\GlobalValue::class,__NAMESPACE__.'\\GlobalValue');
class_alias(\Wasm\MemoryAccessException::class,__NAMESPACE__.'\\MemoryAccessException');
class_alias(\Wasm\UnreachableException::class,__NAMESPACE__.'\\UnreachableException');
class_alias(\Wasm\ExecutionBudget::class,__NAMESPACE__.'\\ExecutionBudget');
class_alias(\Wasm\TrapException::class,__NAMESPACE__.'\\TrapException');
class_alias(\Wasm\Table::class,__NAMESPACE__.'\\Table');
class_alias(\Wasm\Memory::class,__NAMESPACE__.'\\Memory');
class_alias(\Wasm\ResourceLimitException::class,__NAMESPACE__.'\\ResourceLimitException');
class_alias(\Wasm\TableBudget::class,__NAMESPACE__.'\\TableBudget');
class_alias(\Wasm\F32Bits::class,__NAMESPACE__.'\\F32Bits');
class_alias(\Wasm\MemoryBudget::class,__NAMESPACE__.'\\MemoryBudget');
class_alias(\Wasm\DecodeException::class,__NAMESPACE__.'\\DecodeException');
class_alias(\Wasm\LinkingException::class,__NAMESPACE__.'\\LinkingException');
trait ReferenceSubtyping{
	private static function abstract_heap(int$heap,bool$nonnull=false):int{
		if(!in_array($heap,[-16,-17,-18,-19,-20,-21,-22,-23,-15,-14,-13,-12],true)){
			throw new DecodeException('Invalid abstract heap type');
		}
		return($heap&127)+($nonnull?0x100:0);
	}
	private static function is_abstract_ref(int$t):bool{
		return($t>=0x69&&$t<=0x74)||($t>=0x169&&$t<=0x174);
	}
	private static function is_nonnull_ref(int$t):bool{
		return($t>=0x169&&$t<=0x174)||($t>=0x10000&&$t<0x20000);
	}
	// Compare complete recursive groups, with internal references relative to the group.
	private function equivalent_type(int$a,int$b,array&$memo):bool{
		if($a===$b){
			return true;
		}
		$key="$a:$b";
		if(isset($memo[$key])){
			return$memo[$key];
		}
		$x=$this->type_metadata[$a]??null;
		$y=$this->type_metadata[$b]??null;
		if($x===null||$y===null){
			return false;
		}
		$as=$x['group_start'];
		$bs=$y['group_start'];
		$n=$x['group_end']-$as;
		if($a-$as!==$b-$bs||$n!==$y['group_end']-$bs){
			return$memo[$key]=false;
		}
		$ref=function(int$i,int$j)use($as,$bs,$n,&$memo):bool{
			$inside=$i>=$as&&$i<$as+$n;
			$other=$j>=$bs&&$j<$bs+$n;
			if($inside||$other){
				return$inside&&$other&&$i-$as===$j-$bs;
			}
			return$this->equivalent_type($i,$j,$memo);
		};
		for($k=0;$k<$n;$k++){
			$u=$this->type_metadata[$as+$k];
			$v=$this->type_metadata[$bs+$k];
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
			[$qc,$sc,$qt,$st]=$this->types[$bs+$k];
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
	private function reference_subtype(int$a,int$b):bool{
		if($a>=0x10000&&$b>=0x10000&&($b>=0x20000||$a<0x20000)){
			$i=$a&0xffff;
			$j=$b&0xffff;
			$memo=[];
			while(isset($this->type_metadata[$i])){
				if($this->equivalent_type($i,$j,$memo)){
					return true;
				}
				$parent=$this->type_metadata[$i]['supertype'];
				if($parent===null){
					break;
				}
				$i=$parent;
			}
		}
		if($a>=0x10000&&($this->type_metadata[$a&0xffff]['kind']??'')==='struct'){
			return in_array($b&255,[0x6b,0x6d,0x6e],true)&&self::is_abstract_ref($b)&&(!self::is_nonnull_ref($b)||self::is_nonnull_ref($a));
		}
		if($a>=0x10000&&($this->type_metadata[$a&0xffff]['kind']??'')==='array'){
			return self::is_abstract_ref($b)&&in_array($b&255,[0x6a,0x6d,0x6e],true)&&(!self::is_nonnull_ref($b)||self::is_nonnull_ref($a));
		}
		if($a===0x73&&$b>=0x20000&&!isset($this->type_metadata[$b&0xffff]['kind'])){
			return true;
		}
		if($a===0x71&&$b>=0x20000&&in_array($this->type_metadata[$b&0xffff]['kind']??'',['struct','array'],true)){
			return true;
		}
		if(self::is_abstract_ref($a)&&self::is_abstract_ref($b)){
			if(self::is_nonnull_ref($b)&&!self::is_nonnull_ref($a)){
				return false;
			}
			$x=$a&255;
			$y=$b&255;
			return$x===$y||in_array($y,match($x){
				0x71=>[0x6a,0x6b,0x6c,0x6d,0x6e],0x6a,0x6b,0x6c=>[0x6d,0x6e],0x6d=>[0x6e],0x72=>[0x6f],0x73=>[0x70],0x74=>[0x69],default=>[],
			},true);
		}
		return$a===$b||($a===0x16f&&$b===0x6f)||(($a===0x170||$a>=0x10000)&&$b===0x70)||($a>=0x10000&&$a<0x20000&&$b===0x170);
	}
}
