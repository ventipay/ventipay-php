<?php

declare(strict_types=1);

return (new PhpCsFixer\Config())
    // The formatter follows a new PHP some time after it is out: until then it runs on it as it does on the last one it knows.
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS2.0' => true,
        '@PER-CS2.0:risky' => true,
        'declare_strict_types' => true,
        'no_unused_imports' => true,
        'ordered_imports' => true,
        'single_quote' => true,
    ])
    ->setFinder((new PhpCsFixer\Finder())->in(__DIR__)->exclude('vendor'));
