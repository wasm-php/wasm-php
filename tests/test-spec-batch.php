<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$tmp=sys_get_temp_dir().'/wasm-spec-batch-'.bin2hex(random_bytes(5));
mkdir($tmp,0700);
try{
	$bin="$tmp/bin";
	$corpus="$tmp/corpus";
	$out="$tmp/out";
	mkdir($bin);
	mkdir($corpus);
	file_put_contents("$corpus/a.wast",';; a');
	file_put_contents("$corpus/b.wast",';; b');
	file_put_contents("$bin/wast2json","#!/bin/sh\necho 'fixture conversion blocked' >&2\nexit 1\n");
	file_put_contents("$bin/wat2wasm","#!/bin/sh\necho '1.0.fixture'\n");
	chmod("$bin/wast2json",0700);
	chmod("$bin/wat2wasm",0700);
	$cmd='WASM_SPEC_WAST2JSON='.escapeshellarg("$bin/wast2json").' WASM_SPEC_WAT2WASM='.escapeshellarg("$bin/wat2wasm").' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/bin/spec-batch').' '.escapeshellarg($corpus).' '.escapeshellarg($out).' 1 0 1 2>&1';
	exec($cmd,$lines,$status);
	$manifest=json_decode((string)@file_get_contents("$out/manifest.json"),true);
	$entry=$manifest['batches']['0']??null;
	if($status===0||!is_array($entry)||($entry['status']??'')!=='conversion_blocked'||!($entry['conversion_blocked']??false)||($entry['assertion_failed']??true)){
		throw new RuntimeException('Batch manifest did not distinguish converter blockage: '.implode("\n",$lines));
	}
	if(($manifest['attempted_suite_count']??0)!==1||($manifest['complete_corpus_coverage']??true)){
		throw new RuntimeException('Batch coverage accounting incorrect');
	}
	exec(str_replace(' 1 0 1 2>&1',' 1 0 1 --backend=both 2>&1',$cmd),$otherLines,$otherStatus);
	if($otherStatus!==2||!str_contains(implode("\n",$otherLines),'Manifest backend mismatch')){
		throw new RuntimeException('Mixed backend manifest accepted');
	}
	$bothCmd=str_replace(escapeshellarg($out),escapeshellarg($out.'-both'),$cmd);
	exec(str_replace(' 1 0 1 2>&1',' 1 0 1 --backend=both 2>&1',$bothCmd),$bothLines,$bothStatus);
	$both=json_decode((string)file_get_contents($out.'-both/manifest.json'),true);
	if($bothStatus===0||($both['backend']??'')!=='both'||($both['batches']['0']['status']??'')!=='conversion_blocked'){
		throw new RuntimeException('Both backend manifest incorrect');
	}
	echo"Specification batch runner: resumable manifest and converter-blocked classification passed\n";
}finally{
	$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
	foreach($it as$f){
		$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());
	}
	rmdir($tmp);
}
