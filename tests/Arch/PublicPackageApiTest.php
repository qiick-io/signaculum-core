<?php

declare(strict_types=1);

use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

test('product PHP uses public Qiick package classes', function (): void {
    $parser = (new ParserFactory)->createForHostVersion();
    $traverser = new NodeTraverser(new NameResolver);
    $finder = new NodeFinder;
    $root = dirname(__DIR__, 2);
    $files = new AppendIterator;
    foreach (['app', 'database', 'routes', 'config', 'bootstrap', 'tests'] as $directory) {
        $files->append(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory)));
    }

    $deferredUses = [
        'tests/Feature/Oidc/UpstreamOidcAdoptionTest.php' => [
            'Qiick\\Oidc\\Services\\BackChannelLogoutService',
        ],
    ];
    $violations = [];
    $isInternal = [];

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $path = substr($file->getPathname(), strlen($root) + 1);
        $nodes = $traverser->traverse($parser->parse(file_get_contents($file->getPathname())) ?? []);
        $names = array_map(static fn (FullyQualified $name): string => $name->toString(),
            $finder->findInstanceOf($nodes, FullyQualified::class));

        foreach ($finder->find($nodes, static fn ($node): bool => $node instanceof Use_ || $node instanceof GroupUse) as $import) {
            foreach ($import->uses as $symbol) {
                $names[] = ($import instanceof GroupUse ? $import->prefix.'\\' : '').$symbol->name;
            }
        }

        foreach (array_unique($names) as $name) {
            if (! str_starts_with(strtolower($name), 'qiick\\')) {
                continue;
            }

            $isInternal[$name] ??= (class_exists($name) || interface_exists($name) || trait_exists($name))
                && preg_match('/@internal\b/', (new ReflectionClass($name))->getDocComment() ?: '') === 1;

            if ($isInternal[$name] && ! in_array($name, $deferredUses[$path] ?? [], true)) {
                $violations[] = $path.' uses '.$name;
            }
        }
    }

    expect($violations)->toBe([], implode(PHP_EOL, $violations));
});
