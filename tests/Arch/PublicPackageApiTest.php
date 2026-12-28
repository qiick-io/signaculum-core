<?php

declare(strict_types=1);

use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

test('application code uses public Access, MCP OAuth and Settings classes', function (): void {
    $parser = (new ParserFactory)->createForHostVersion();
    $traverser = new NodeTraverser(new NameResolver);
    $finder = new NodeFinder;
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app'));
    $violations = [];
    $isInternal = [];

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $nodes = $traverser->traverse($parser->parse(file_get_contents($file->getPathname())) ?? []);
        $names = array_map(static fn (FullyQualified $name): string => $name->toString(),
            $finder->findInstanceOf($nodes, FullyQualified::class));

        foreach ($finder->find($nodes, static fn ($node): bool => $node instanceof Use_ || $node instanceof GroupUse) as $import) {
            foreach ($import->uses as $symbol) {
                $names[] = ($import instanceof GroupUse ? $import->prefix.'\\' : '').$symbol->name;
            }
        }

        foreach (array_unique($names) as $name) {
            $namespace = explode('\\', strtolower($name), 3);
            if ($namespace[0] !== 'qiick' || ! in_array($namespace[1] ?? null, ['access', 'mcpoauth', 'settings'], true)) {
                continue;
            }

            $isInternal[$name] ??= (class_exists($name) || interface_exists($name) || trait_exists($name))
                && preg_match('/@internal\b/', (new ReflectionClass($name))->getDocComment() ?: '') === 1;

            if ($isInternal[$name]) {
                $violations[] = $file->getPathname().' uses '.$name;
            }
        }
    }

    expect($violations)->toBe([], implode(PHP_EOL, $violations));
});
