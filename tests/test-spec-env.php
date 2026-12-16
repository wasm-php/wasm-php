<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$tmp=sys_get_temp_dir().'/wasm-spec-env-'.bin2hex(random_bytes(5));
mkdir($tmp,0700);
try{
	$bin="$tmp/bin";
	$corpus="$tmp/spec/test/core";
	mkdir($bin,0700);
	mkdir($corpus,0700,true);
	file_put_contents("$corpus/smoke.wast",';; smoke fixture');
	foreach(['wast2json','wat2wasm']as$tool){
		file_put_contents("$bin/$tool","#!/bin/sh\necho '1.0.test'\n");
		chmod("$bin/$tool",0700);
	}
	$cmd='PATH='.escapeshellarg($bin).' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/bin/spec-env').' '.escapeshellarg($corpus).' 2>&1';
	exec($cmd,$out,$status);
	if($status!==0||!str_contains(implode("\n",$out),'WAST files: 1')){
		throw new RuntimeException('valid paired toolchain was rejected: '.implode("\n",$out));
	}
	file_put_contents("$bin/wat2wasm","#!/bin/sh\necho '1.0.other'\n");
	chmod("$bin/wat2wasm",0700);
	exec($cmd,$out2,$status2);
	if($status2===0||!str_contains(implode("\n",$out2),'versions differ')){
		throw new RuntimeException('mismatched WABT versions were accepted');
	}
	echo"Specification environment preflight: paired tools accepted; mismatched versions rejected\n";
}finally{
	$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
	foreach($it as$f){
		$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());
	}
	rmdir($tmp);
}
