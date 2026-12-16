<?php
declare(strict_types=1);
namespace Wasm;
final readonly class CompilerConfig{
	public function __construct(
		public int$max_input_bytes=1048576,
		public int$max_decoded_instructions=1000000,
		public int$max_structural_work=10000000,
		public int$max_block_depth=1024,
		public int$max_function_locals=10000,
		public int$max_module_locals=100000,
		public int$max_output_bytes=134217728,
		public int$max_vector_length=10000,
	){
		if($max_input_bytes<1||$max_input_bytes>16777215||$max_decoded_instructions<1||$max_structural_work<1||$max_block_depth<0||$max_block_depth>1024||$max_function_locals<0||$max_module_locals<0||$max_output_bytes<1||$max_vector_length<1||$max_vector_length>1000000){
			throw new \InvalidArgumentException('Invalid compilation limits');
		}
	}
}
