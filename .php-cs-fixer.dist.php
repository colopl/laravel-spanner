<?php

declare(strict_types=1);

$finder = (new PhpCsFixer\Finder())
    ->in('src')
    ->in('tests')
;

return (new PhpCsFixer\Config())
    // Required because native_function_invocation is classified as risky.
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS2.0' => true,
        // Preserve the multi-line format for auto-generated empty blocks.
        'single_line_empty_body' => false,
        // Import compiler-optimized native functions with `use function`, same as laravel/framework#62914.
        // native_function_invocation fully qualifies the calls, then global_namespace_import turns them into imports.
        'native_function_invocation' => [
            'include' => ['@compiler_optimized'],
            'scope' => 'namespaced',
            'strict' => false,
        ],
        'global_namespace_import' => [
            'import_classes' => null,
            'import_constants' => null,
            'import_functions' => true,
        ],
    ])
    ->setFinder($finder)
    ;
