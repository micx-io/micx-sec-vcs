<?php

declare(strict_types=1);

namespace Micx\SecVcs;

/** Internal mock publish baseline. Call only while holding the workspace lock. */
final class MockSnapshot
{
    private readonly string $path;

    public function __construct(Storage $storage, string $relative, string $url, string $branch)
    {
        $key = hash('sha256', json_encode([$relative, $url, $branch], JSON_THROW_ON_ERROR));
        $this->path = $storage->mockStateDirectory() . '/mock-' . $key . '.sha256';
    }

    /** Establish the baseline once; subsequent pulls preserve unpublished changes. */
    public function initialize(string $directory): void
    {
        if ($this->read() === null) {
            $this->publish($directory);
        }
    }

    /** Compare against the published baseline; unknown state is conservatively dirty. */
    public function hasChanges(string $directory): bool
    {
        $published = $this->read();

        return $published === null || $published !== $this->fingerprint($directory);
    }

    /** Replace the published baseline atomically, without modifying the checkout. */
    public function publish(string $directory): void
    {
        $fingerprint = $this->fingerprint($directory);
        // Prüfe auch beim Push, dass kein ungültiger Snapshot-Pfad übernommen wird.
        $this->read();
        $temporary = tempnam(dirname($this->path), 'mock-');
        if ($temporary === false) {
            throw new Fault('IO_ERROR', 'Cannot create mock snapshot: ' . $this->path);
        }

        try {
            if (dirname($temporary) !== dirname($this->path)
                || file_put_contents($temporary, $fingerprint) !== strlen($fingerprint)
                || !chmod($temporary, 0666)
                || !rename($temporary, $this->path)) {
                throw new Fault('IO_ERROR', 'Cannot save mock snapshot: ' . $this->path);
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function read(): ?string
    {
        clearstatcache(true, $this->path);
        if (is_link($this->path)) {
            throw new Fault('INVALID_PATH', 'Mock snapshot must not be a symlink: ' . $this->path);
        }
        if (!file_exists($this->path)) {
            return null;
        }
        if (!is_file($this->path) || !is_readable($this->path) || filesize($this->path) !== 64) {
            throw new Fault('IO_ERROR', 'Invalid mock snapshot: ' . $this->path);
        }

        $value = file_get_contents($this->path);
        if ($value === false || !preg_match('/^[a-f0-9]{64}$/D', $value)) {
            throw new Fault('IO_ERROR', 'Cannot read valid mock snapshot: ' . $this->path);
        }

        return $value;
    }

    private function fingerprint(string $directory): string
    {
        // Keine Symlinks oder internen Metadaten durchsuchen, auch nicht rekursiv.
        $tree = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $item): bool => !$item->isLink()
                && strcasecmp($item->getFilename(), '.git') !== 0
                && !str_starts_with($item->getFilename(), '.mix-vcs'),
        );
        $files = [];
        foreach (new \RecursiveIteratorIterator($tree) as $file) {
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }

            $path = $file->getPathname();
            $hash = hash_file('sha256', $path);
            if ($hash === false) {
                throw new Fault('IO_ERROR', 'Cannot fingerprint mock workspace file: ' . $path);
            }
            $files[substr($path, strlen($directory) + 1)] = $hash;
        }

        // Stabile Reihenfolge und binärsichere Pfade; auch Umbenennungen ändern den Hash.
        ksort($files, SORT_STRING);

        return hash('sha256', serialize($files));
    }
}
