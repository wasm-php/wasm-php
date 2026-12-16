<?php
require __DIR__.'/spec/run.php';
foreach(['cast failure'=>'Reference cast failed','out of bounds array access'=>'Array bounds','null array reference'=>'Null array reference','null i31 reference'=>'Null i31 reference','null structure reference'=>'Null struct reference']as$expected=>$message){
	if(!trapMatches(new Wasm\TrapException($message),$expected)||trapMatches(new Wasm\TrapException('unrelated'),$expected)||trapMatches(new RuntimeException($message),$expected)){
		throw new RuntimeException('Incorrect trap matching: '.$expected);
	}
}
echo"GC trap matching passed\n";
