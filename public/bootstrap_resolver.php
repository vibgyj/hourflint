<?php

declare(strict_types=1);

if (!function_exists('hourflintResolveAppRoot')) {
    function hourflintResolveAppRoot(array $server, string $publicDir): string
    {
        // HOURFLINT_ROOT is the current name; SPRINTASK_ROOT (the app's former name)
        // is still honoured so existing deployments keep working after the rename.
        $envRoot = '';
        foreach (['HOURFLINT_ROOT', 'SPRINTASK_ROOT'] as $name) {
            $value = getenv($name);
            if (!is_string($value) || trim($value) === '') {
                $value = $server[$name] ?? null;
            }
            if (is_string($value) && trim($value) !== '') {
                $envRoot = $value;
                break;
            }
        }

        $root = trim($envRoot) !== '' ? rtrim(trim($envRoot), '/\\') : dirname($publicDir);
        if ($root === '') {
            $root = DIRECTORY_SEPARATOR;
        }

        return $root;
    }

    function hourflintResolveBootstrapPath(array $server, string $publicDir): string
    {
        $root = hourflintResolveAppRoot($server, $publicDir);

        return $root . '/src/bootstrap.php';
    }

    function hourflintRequireBootstrapPath(string $bootstrapPath): void
    {
        if (!is_file($bootstrapPath)) {
            throw new RuntimeException('Hourflint is misconfigured. Could not find src/bootstrap.php. Set HOURFLINT_ROOT to the private application directory that contains src/bootstrap.php.');
        }
    }
}
