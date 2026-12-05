<?php

use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\Facades\File;

/**
 * Guards against what a careless merge leaves behind: an import of a class that no longer exists, a
 * Filament page pointing at a view that is gone, or a class used without being imported (this broke
 * sign-in once, and the create pages once).
 */
it('imports only classes that exist', function (): void {
    $missing = [];

    foreach (File::allFiles(base_path('app')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        preg_match_all('/^use (App\x5c[A-Za-z0-9_\x5c]+)(?: as \w+)?;/m', $file->getContents(), $matches);

        foreach ($matches[1] as $class) {
            if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class) && ! enum_exists($class)) {
                $missing[] = $file->getRelativePathname()." imports $class";
            }
        }
    }

    expect($missing)->toBe([]);
});

it('points every Filament page and view() call at a view that exists', function (): void {
    $missing = [];

    foreach (File::allFiles(base_path('app')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        preg_match_all('/\$view\s*=\s*\'([a-z0-9._-]+)\'|\bview\(\s*\'([a-z0-9._-]+)\'/', $file->getContents(), $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $view = $match[2] ?? $match[1];

            if (! view()->exists($view)) {
                $missing[] = $file->getRelativePathname()." uses view $view";
            }
        }
    }

    expect($missing)->toBe([]);
});

it('uses no class in app/ that it neither imports nor declares nor finds in its namespace', function (): void {
    $global = ['self', 'static', 'parent', 'Closure', 'CustomEvent'];
    $unresolved = [];

    foreach (File::allFiles(base_path('app')) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $source = $file->getContents();
        $namespace = preg_match('/^namespace\s+([^;]+);/m', $source, $m) ? $m[1] : '';

        $imported = [];
        preg_match_all('/^use\s+([^;{]+?)(?:\s+as\s+(\w+))?;/m', $source, $uses, PREG_SET_ORDER);
        foreach ($uses as $use) {
            $parts = explode(chr(92), trim($use[1]));
            $imported[strtolower($use[2] ?? end($parts))] = true;
        }
        preg_match_all('/^use\s+[^;{]+\{([^}]+)\};/m', $source, $groups);
        foreach ($groups[1] as $group) {
            foreach (explode(',', $group) as $name) {
                if (preg_match('/(\w+)(?:\s+as\s+(\w+))?\s*$/', trim($name), $n)) {
                    $imported[strtolower($n[2] ?? $n[1])] = true;
                }
            }
        }

        preg_match_all('/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $source, $declared);
        $declared = array_map('strtolower', $declared[1]);

        // Strings and comments are not code.
        $code = preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m', '/\'(?:[^\'\x5c]|\x5c.)*\'/', '/"(?:[^"\x5c]|\x5c.)*"/'], ['', '', "''", '""'], $source);

        preg_match_all('/(?<![\x5c\w$>:])([A-Z]\w*)\s*::|\bnew\s+([A-Z]\w*)|\binstanceof\s+([A-Z]\w*)|(?:\(|,)\s*\??([A-Z]\w*)\s+\$|\)\s*:\s*\??([A-Z]\w*)\b/', $code, $found, PREG_SET_ORDER);

        foreach ($found as $hit) {
            $name = collect(array_slice($hit, 1))->first(fn ($v) => filled($v));
            $key = strtolower($name);

            if (in_array($name, $global, true) || isset($imported[$key]) || in_array($key, $declared, true)) {
                continue;
            }

            $qualified = ($namespace !== '' ? $namespace.chr(92) : '').$name;

            if (class_exists($qualified) || interface_exists($qualified) || enum_exists($qualified) || trait_exists($qualified)
                || class_exists($name, false) || interface_exists($name, false) || enum_exists($name, false)
                || array_key_exists($name, AliasLoader::getInstance()->getAliases())) {
                continue;
            }

            $unresolved[] = $file->getRelativePathname()." uses $name";
        }
    }

    expect(array_values(array_unique($unresolved)))->toBe([]);
});
