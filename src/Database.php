<?php

declare(strict_types=1);

namespace App;

use PDO;

final class Database
{
    private PDO $pdo;

    public function __construct(private readonly string $path)
    {
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $this->pdo = new PDO('sqlite:' . $this->path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON;');
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function migrate(string $schemaFile): void
    {
        $schema = file_get_contents($schemaFile);
        if ($schema === false) {
            throw new \RuntimeException('Failed to read schema: ' . $schemaFile);
        }

        // Fingerprint of schema.sql kept in SQLite's user_version, so the DDL only
        // runs when the file changes instead of on every request. (Never 0, which
        // is what a fresh database reports.)
        $version = (crc32($schema) & 0x7fffffff) ?: 1;
        if ((int) $this->pdo->query('PRAGMA user_version')->fetchColumn() === $version) {
            return;
        }

        $this->pdo->exec($schema);
        $this->pdo->exec('PRAGMA user_version = ' . $version);
    }
}
