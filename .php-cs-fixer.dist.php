<?php

declare(strict_types=1);

$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__ . '/src', __DIR__ . '/examples', __DIR__ . '/tests'])
    ->append([__FILE__, __DIR__ . '/bin/slim-amphp-load']);

return (new PhpCsFixer\Config())
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRules(['@PSR12' => true])
    ->setFinder($finder);
