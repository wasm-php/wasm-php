<?php
declare(strict_types=1);
spl_autoload_register(static function(string$class):void{
	$prefix='Wasm\\';
	if(!str_starts_with($class,$prefix)){
		return;
	}
	$path=__DIR__.'/src/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
	if(is_file($path)){
		require_once$path;
	}elseif(in_array($class,['Wasm\\Wasi','Wasm\\WasiExit'],true)){
		require_once __DIR__.'/src/Runtime/runtime.php';
		require_once __DIR__.'/src/Runtime/wasi.php';
	}elseif(in_array($class,['Wasm\\ArithmeticTrapException','Wasm\\ValidationException','Wasm\\TableAccessException','Wasm\\Exception','Wasm\\GlobalValue','Wasm\\MemoryAccessException','Wasm\\UnreachableException','Wasm\\ExecutionBudget','Wasm\\TrapException','Wasm\\Table','Wasm\\Memory','Wasm\\ResourceLimitException','Wasm\\TableBudget','Wasm\\F32Bits','Wasm\\MemoryBudget','Wasm\\DecodeException','Wasm\\LinkingException','Wasm\\FunctionRef','Wasm\\ModuleInstance','Wasm\\ScopedHostCallback','Wasm\\Module'],true)){
		require_once __DIR__.'/src/Runtime/runtime.php';
	}
});
