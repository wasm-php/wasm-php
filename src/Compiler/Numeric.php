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
trait Numeric{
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
			throw new \Wasm\Compiler\Exception('Unsupported numeric opcode');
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
			throw new \Wasm\Compiler\ArithmeticTrapException('Division by zero');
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
				3=>self::add64($x,$y),4=>self::sub64($x,$y),5=>self::mul64($x,$y),6=>$y===0?throw new \Wasm\ArithmeticTrapException('Division by zero'):(($x===($wide?PHP_INT_MIN:-2147483648)&&$y===-1)?throw new \Wasm\Compiler\ArithmeticTrapException('Integer overflow'):intdiv($x,$y)),7=>$wide?self::udiv($x,$y)[0]:($v?intdiv($u,$v):throw new \Wasm\Compiler\ArithmeticTrapException('Division by zero')),8=>$y===0?throw new \Wasm\Compiler\ArithmeticTrapException('Division by zero'):($y===-1?0:$x%$y),9=>$wide?self::udiv($x,$y)[1]:($v?$u%$v:throw new \Wasm\Compiler\ArithmeticTrapException('Division by zero')),10=>$x&$y,11=>$x|$y,12=>$x^$y,13=>$x<<$n,14=>$x>>$n,15=>$shr($x,$n),16=>$n===0?$x:($x<<$n)|$shr($x,$bits-$n),17=>$n===0?$x:$shr($x,$n)|($x<<($bits-$n)),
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
				throw new \Wasm\Compiler\ArithmeticTrapException(is_nan($v)?'Invalid integer conversion':'Integer overflow');
			}
			if($wide&&$unsigned&&$v>=2**63){
				return((int)($v-2**63))|PHP_INT_MIN;
			}
			return$wide?(int)$v:self::i32((int)$v);
		}
		return match($op){
			0xa7,0xac=>self::i32($x),0xad=>$x&0xffffffff,0xb2=>self::f32($x),0xb3=>self::f32($x&0xffffffff),0xb4=>self::integerFloat($x,false,24),0xb5=>self::integerFloat($x,true,24),0xb6=>self::f32(is_nan($x)?unpack('e',pack('P',unpack('P',pack('e',$x))[1]|0x8000000000000))[1]:$x),0xbb=>is_nan($x)?unpack('e',pack('P',unpack('P',pack('e',$x))[1]|0x8000000000000))[1]:$x,0xb7,0xb9=>(float)$x,0xb8=>(float)($x&0xffffffff),0xba=>self::integerFloat($x,true,53),0xbc=>self::i32(unpack('V',F32Bits::encode($x))[1]),0xbd=>unpack('P',pack('e',$x))[1],0xbe=>F32Bits::decode(pack('V',$x)),0xbf=>unpack('e',pack('P',$x))[1],0xc0=>($x<<56)>>56,0xc1,0xc3=>($x<<48)>>48,0xc2=>($x<<56)>>56,0xc4=>($x<<32)>>32,default=>throw new \Wasm\Compiler\Exception('Unsupported numeric opcode'),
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
		if(!in_array($t,[0x7f,0x7e,0x7d,0x7c,0x7b,0x70,0x6f,0x69,0x6a,0x6b,0x6c,0x6d,0x6e,0x71,0x72,0x73,0x74],true)){
			throw new \Wasm\Compiler\Exception('Unsupported value type');
		}
		return$t;
	}
	private static function f32(float$v):float{
		return F32Bits::decode(F32Bits::encode($v));
	}
	private function value(mixed$v,int$t):mixed{
		if($t===0x7b){
			if(!is_string($v)||strlen($v)!==16){
				throw new \Wasm\Compiler\Exception("Expected 16-byte v128");
			}
			return$v;
		}
		if($t===0x6f){
			if($v!==null&&!is_object($v)){
				throw new \Wasm\Compiler\Exception("Expected external object");
			}
			return$v;
		}
		if($t===0x70){
			if(!is_int($v)||($v!==-1&&!isset($this->functions[$v])&&!isset($this->foreign_refs[$v]))){
				throw new \Wasm\Compiler\Exception("Invalid function reference");
			}
			return$v;
		}
		if($t>=0x7e){
			if(!is_int($v)){
				throw new \Wasm\Compiler\Exception('Expected integer');
			}
			return$t===0x7f?self::i32($v):$v;
		}
		if(!is_float($v)&&!is_int($v)){
			throw new \Wasm\Compiler\Exception('Expected number');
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
			throw new \Wasm\Compiler\Exception('Stack underflow');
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
}
