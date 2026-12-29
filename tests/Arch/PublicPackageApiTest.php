<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPStan\Analyser\FileAnalyser;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Registry as CollectorRegistry;
use PHPStan\DependencyInjection\ContainerFactory;
use PHPStan\Rules\DirectRegistry;
use PHPStan\Type\Constant\ConstantStringType;
use Symfony\Component\Finder\Finder;

const PACKAGE_API_NEGATIVE_CONTROL = 'tests/Fixtures/PackageApiNegativeControl.php';

test('product PHP uses public Qiick package classes and methods', function (): void {
    $root = dirname(__DIR__, 2);
    $directories = array_map(static fn (string $directory): string => $root.'/'.$directory,
        ['app', 'database', 'routes', 'config', 'bootstrap', 'tests']);
    $files = Finder::create()->files()->name('*.php')->in($directories)
        ->filter(static fn (SplFileInfo $file): bool => $file->getPathname() !== $root.'/'.PACKAGE_API_NEGATIVE_CONTROL);

    $violations = findInternalPackageApiUses($files);

    expect($violations)->toBe([], implode(PHP_EOL, $violations));
});

test('the package API guard reports internal methods called on public classes', function (): void {
    $fixture = new SplFileInfo(dirname(__DIR__, 2).'/'.PACKAGE_API_NEGATIVE_CONTROL);

    expect(findInternalPackageApiUses([$fixture]))->toEqualCanonicalizing([
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\\Access\\EffectivePermissionResolver::cachedVerdictCount',
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\\Access\\EffectivePermissionResolver::flushIfResolved',
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\\Access\\EffectivePermissionResolver::hasEffectiveSuperAdminAssignment',
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\\Access\\EffectivePermissionResolver::isAccountActive',
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\\Oidc\\Services\\SsoLoginAuthorizationService::pullCallbackLogin',
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\\Oidc\\Services\\SsoLoginAuthorizationService::pullSecondFactor',
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\\Oidc\\Services\\SsoLoginAuthorizationService::recordCallbackLogin',
        PACKAGE_API_NEGATIVE_CONTROL.' uses Qiick\\Oidc\\Services\\StepUpAuthenticationService::__construct',
    ]);
});

/**
 * Use the same scan for product sources and the fixture so the negative control verifies the guard itself.
 *
 * @param  iterable<SplFileInfo>  $files
 * @return list<string>
 */
function findInternalPackageApiUses(iterable $files): array
{
    $parser = (new ParserFactory)->createForHostVersion();
    $traverser = new NodeTraverser(new NameResolver);
    $finder = new NodeFinder;
    $root = dirname(__DIR__, 2);
    $violations = [];
    $isInternal = [];
    $internalMethodNames = [];
    $candidateFiles = [];
    $isMethodCall = static fn (Node $node): bool => $node instanceof MethodCall
        || $node instanceof NullsafeMethodCall || $node instanceof StaticCall;

    // Read declarations without loading classes that may depend on optional packages.
    $packageSources = glob($root.'/vendor/qiick/*/src', GLOB_ONLYDIR) ?: [];
    foreach (Finder::create()->files()->name('*.php')->contains('@internal')->in($packageSources) as $file) {
        foreach ($finder->findInstanceOf($parser->parse($file->getContents()) ?? [], ClassLike::class) as $class) {
            foreach ($class->getMethods() as $method) {
                if (preg_match('/@internal\b/', $method->getDocComment()?->getText() ?? '') === 1) {
                    $internalMethodNames[$method->name->toLowerString()] = true;
                }
            }
        }
    }

    foreach ($files as $file) {
        $path = substr($file->getPathname(), strlen($root) + 1);
        $nodes = $traverser->traverse($parser->parse(file_get_contents($file->getPathname())) ?? []);

        // Resolve receiver types only in files with a call that could use an internal method.
        if ($finder->findFirst($nodes, static fn (Node $node): bool => $isMethodCall($node)
            && (! $node->name instanceof Identifier || isset($internalMethodNames[$node->name->toLowerString()]))) !== null) {
            $candidateFiles[] = $file->getPathname();
        }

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
            if ($isInternal[$name]) {
                $violations[] = $path.' uses '.$name;
            }
        }

        foreach ($finder->findInstanceOf($nodes, New_::class) as $construction) {
            $class = $construction->class;
            if (! $class instanceof FullyQualified || ! str_starts_with($class->toLowerString(), 'qiick\\')) {
                continue;
            }

            $name = $class->toString();
            if (! ($isInternal[$name] ?? false) && class_exists($name)
                && preg_match('/@internal\b/', (new ReflectionClass($name))->getConstructor()?->getDocComment() ?: '') === 1) {
                $violations[] = $path.' uses '.$name.'::__construct';
            }
        }
    }

    if ($candidateFiles !== []) {
        $analysis = (new ContainerFactory($root))->create(
            sys_get_temp_dir().'/signaculum-package-api-phpstan-'.hash('sha256', $root),
            [__DIR__.'/package-api-phpstan.neon'],
            $candidateFiles,
            composerAutoloaderProjectPaths: [$root],
        );
        $analyser = $analysis->getByType(FileAnalyser::class);
        $analysis->getService('pathRoutingParser')->setAnalysedFiles($candidateFiles);
        $analysedFiles = array_fill_keys($candidateFiles, true);
        $rules = new DirectRegistry([]);
        $collectors = new CollectorRegistry([]);

        foreach ($candidateFiles as $path) {
            $result = $analyser->analyseFile($path, $analysedFiles, $rules, $collectors, static function (Node $node, Scope $scope) use ($isMethodCall, $internalMethodNames, $root, &$violations): void {
                if (! $isMethodCall($node)) {
                    return;
                }

                // shortcut: dynamic method names must resolve to constant strings, extend if the product introduces dynamic dispatch to package APIs.
                $methodNames = $node->name instanceof Identifier ? [$node->name->toString()] : array_map(
                    static fn (ConstantStringType $name): string => $name->getValue(),
                    $scope->getType($node->name)->getConstantStrings(),
                );
                $methodNames = array_filter($methodNames, static fn (string $name): bool => isset($internalMethodNames[strtolower($name)]));
                if ($methodNames === []) {
                    return;
                }

                $type = match (true) {
                    $node instanceof StaticCall && $node->class instanceof Name => $scope->resolveTypeByName($node->class),
                    $node instanceof StaticCall => $scope->getType($node->class)->getObjectTypeOrClassStringObjectType(),
                    default => $scope->getType($node->var),
                };

                foreach ($type->getObjectClassReflections() as $class) {
                    foreach ($methodNames as $name) {
                        if (! $class->hasNativeMethod($name)) {
                            continue;
                        }

                        $method = $class->getNativeMethod($name);
                        $declaringClass = $method->getDeclaringClass()->getName();
                        if (str_starts_with($declaringClass, 'Qiick\\') && $method->isInternal()->yes()) {
                            $relativePath = substr($scope->getFile(), strlen($root) + 1);
                            $violations[] = $relativePath.' uses '.$declaringClass.'::'.$method->getName();
                        }
                    }
                }
            });

            expect($result->getErrors())->toBe([]);
        }
    }

    return array_values(array_unique($violations));
}
