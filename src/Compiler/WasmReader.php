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
final class WasmReader{
	private int$p;
	private int$end;
	public function __construct(private string$data,int$offset=0,?int$length=null,private int$max_vector_length=10000){
		$size=strlen($data);
		if($offset<0||$offset>$size||($length!==null&&($length<0||$length>$size-$offset))){
			throw new \Wasm\Compiler\DecodeException('Unexpected EOF');
		}
		$this->p=$offset;
		$this->end=$offset+($length??($size-$offset));
	}
	public function position():int{
		return$this->p;
	}
	public function done():bool{
		return$this->p===$this->end;
	}
	public function slice(int$n):self{
		if($n<0||$n>$this->end-$this->p){
			throw new \Wasm\Compiler\DecodeException('Unexpected EOF');
		}
		$child=new self($this->data,$this->p,$n,$this->max_vector_length);
		$this->p+=$n;
		return$child;
	}
	public function take(int$n):string{
		if($n<0||$n>$this->end-$this->p){
			throw new \Wasm\Compiler\DecodeException('Unexpected EOF');
		}
		$s=substr($this->data,$this->p,$n);
		$this->p+=$n;
		return$s;
	}
	public function byte():int{
		if($this->p>=$this->end){
			throw new \Wasm\Compiler\DecodeException('Unexpected EOF');
		}
		return ord($this->data[$this->p++]);
	}
	public function leb(bool$signed=false):int{
		$v=0;
		for($i=0;$i<5;$i++){
			$b=$this->byte();
			$x=$b&127;
			if($i===4&&($signed?($x>7&&$x<120):$x>15)){
				throw new \Wasm\Compiler\DecodeException('LEB overflow');
			}
			$v|=$x<<(7*$i);
			if(!($b&128)){
				if($signed&&($b&64)){
					$v-=1<<(7*($i+1));
				}
				return$v;
			}
		}
		throw new \Wasm\Compiler\DecodeException('Invalid LEB');
	}
	public function s33():int{
		$v=0;
		for($i=0;$i<5;$i++){
			$b=$this->byte();
			$x=$b&127;
			if($i===4&&$x>15&&$x<112){
				throw new DecodeException('s33 LEB overflow');
			}
			$v|=$x<<(7*$i);
			if(!($b&128)){
				return($b&64)?$v-(1<<(7*($i+1))):$v;
			}
		}
		throw new DecodeException('Invalid s33 LEB');
	}
	// Unsigned 64-bit LEB represented as a signed PHP bit pattern.
	public function u64():int{
		$v=0;
		for($i=0;$i<10;$i++){
			$b=$this->byte();
			$x=$b&127;
			if($i===9&&$x>1){
				throw new DecodeException('u64 LEB overflow');
			}
			$v|=$x<<(7*$i);
			if(!($b&128)){
				return$v;
			}
		}
		throw new DecodeException('Invalid u64 LEB');
	}
	public function i64():int{
		$v=0;
		for($i=0;$i<10;$i++){
			$b=$this->byte();
			$x=$b&127;
			if($i===9&&$x!==0&&$x!==127){
				throw new \Wasm\Compiler\DecodeException('i64 LEB overflow');
			}
			$v|=$x<<(7*$i);
			if(!($b&128)){
				if($i<9&&($b&64)){
					$v|=-1<<(7*($i+1));
				}
				return$v;
			}
		}
		throw new \Wasm\Compiler\DecodeException('Invalid i64 LEB');
	}
	public function name():string{
		$s=$this->take($this->leb());
		if(!preg_match('//u',$s)){
			throw new \Wasm\Compiler\DecodeException('Invalid UTF-8 name');
		}
		return$s;
	}
	public function count():int{
		$n=$this->leb();
		if($n>$this->max_vector_length){
			throw new \Wasm\Compiler\ResourceLimitException('Vector limit');
		}
		return$n;
	}
}
