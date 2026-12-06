<?php

declare(strict_types=1);

/*
 * Writes the SDK's exported names in the format of conformance/tools/surface.py (plan section 2.1).
 *
 *     php tools/surface.php build/surface.json
 *     python3 conformance/tools/surface.py check --language php --actual build/surface.json
 *
 * It loads every class in src/ through the root autoloader and lists, with Reflection, each type and its public
 * members, skipping anything tagged @internal (the boundary roave BC check uses too). A member counts on the class
 * that declares it; surface.py adds inherited members from "parents". Left out as the language's own members, not the
 * SDK's: magic methods other than __construct (__serialize, __debugInfo...), the members every backed enum gets
 * (cases, from, tryFrom, name, value) and what Exception declares (getMessage, getPrevious...).
 */

$root = \dirname(__DIR__);
$output = $argv[1] ?? null;
if (!\is_string($output)) {
    \fwrite(STDERR, "usage: php tools/surface.php <surface.json>\n");

    exit(2);
}

require $root.'/vendor/autoload.php';

const SDK_NAMESPACE = 'AlsoAsked\Api\\';

$isInternal = static fn (false|string $doc): bool => \is_string($doc) && \preg_match('/^\s*\*?\s*@internal\b/m', $doc) === 1;

$classes = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/src', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
        continue;
    }
    $relative = \substr($file->getPathname(), \strlen($root.'/src/'), -\strlen('.php'));
    $class = SDK_NAMESPACE.\str_replace('/', '\\', $relative);
    if (!\class_exists($class) && !\enum_exists($class) && !\interface_exists($class) && !\trait_exists($class)) {
        \fwrite(STDERR, "{$file->getPathname()} declares no {$class}\n");

        exit(1);
    }
    $classes[] = $class;
}
\sort($classes);

$entries = [];
$parents = [];
$add = static function (array $owner, string $symbol, string $kind) use (&$entries): void {
    $entries[] = ['owner' => $owner, 'symbol' => $symbol, 'kind' => $kind];
};

foreach ($classes as $name) {
    $class = new ReflectionClass($name);
    if ($isInternal($class->getDocComment())) {
        continue;
    }
    $kind = match (true) {
        $class->isEnum() => 'enum',
        $class->isSubclassOf(Throwable::class) => 'error class',
        \str_starts_with($name, SDK_NAMESPACE.'Model\\') => 'model',
        default => 'class',
    };
    $add([], $name, $kind);

    $parent = $class->getParentClass();
    if ($parent !== false && \str_starts_with($parent->getName(), SDK_NAMESPACE) && !$isInternal($parent->getDocComment())) {
        $parents[$name] = $parent->getName();
    }

    if (\enum_exists($name)) {
        foreach ((new ReflectionEnum($name))->getCases() as $case) {
            $add([$name], $case->getName(), 'enum case');
        }
    }

    foreach ($class->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $constant) {
        if ($constant->isEnumCase() || $constant->getDeclaringClass()->getName() !== $name || $isInternal($constant->getDocComment())) {
            continue;
        }
        $add([$name], $constant->getName(), 'constant');
    }

    foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
        if ($property->getDeclaringClass()->getName() !== $name || $isInternal($property->getDocComment())) {
            continue;
        }
        if ($class->isEnum() && \in_array($property->getName(), ['name', 'value'], true)) {
            continue;
        }
        $add([$name], $property->getName(), 'property');
    }

    foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->getDeclaringClass()->getName() !== $name || $method->isInternal() || $isInternal($method->getDocComment())) {
            continue;
        }
        $methodName = $method->getName();
        if (\str_starts_with($methodName, '__') && $methodName !== '__construct') {
            continue;
        }
        $add([$name], $methodName, match (true) {
            $method->isConstructor() => 'constructor',
            $method->isStatic() => 'static method',
            default => 'method',
        });
        foreach ($method->getParameters() as $parameter) {
            $add([$name, $methodName], $parameter->getName(), 'parameter');
        }
    }
}

$json = \json_encode(
    ['language' => 'php', 'entries' => $entries, 'parents' => $parents],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
);
if (!\is_dir(\dirname($output)) && !\mkdir(\dirname($output), 0o777, true) && !\is_dir(\dirname($output))) {
    \fwrite(STDERR, "can't create the directory of {$output}\n");

    exit(1);
}
\file_put_contents($output, $json."\n");
\fwrite(STDOUT, \sprintf("Wrote %d entries for %d types to %s\n", \count($entries), \count(\array_filter($entries, static fn (array $e): bool => $e['owner'] === [])), $output));
