<?php
declare(strict_types=1);
namespace Micx\SecVcs;
use Phore\VCS\Git\GitRepository;
/** phore/vcs adapter: replaces shell execution and insecure SSH defaults. */
final class SecureGit extends GitRepository
{
    private const PULL_STASH_MESSAGE = 'MICX pull recovery';

    public function __construct(string $url, private string $work, private string $gitDir, private string $key, private string $knownHosts)
    {
        parent::__construct($url, $work, 'MICX', 'micx@localhost');
    }
    public function run(array $args, bool $remote = false, int $maxBytes = 3145728): string
    {
        $base = ['git', '--git-dir='.$this->gitDir, '--work-tree='.$this->work,
            '-c', 'core.hooksPath=/dev/null', '-c', 'core.fsmonitor=false', '-c', 'core.attributesFile=/dev/null',
            '-c', 'core.sshCommand=ssh -F /dev/null -o BatchMode=yes -o StrictHostKeyChecking=accept-new -o IdentitiesOnly=yes -o ConnectTimeout=10 -o UserKnownHostsFile='.escapeshellarg($this->knownHosts).' -i '.escapeshellarg($this->key),
            '-c', 'protocol.allow=never', '-c', 'protocol.ssh.allow=always', '-c', 'protocol.file.allow=never',
            '-c', 'submodule.recurse=false', '-c', 'commit.gpgSign=false', '-c', 'tag.gpgSign=false',
            '-c', 'user.name=MICX', '-c', 'user.email=micx@localhost'];
        if (($args[0] ?? '') === 'init') { array_splice($base, 1, 2); }
        $env = ['PATH'=>'/usr/local/bin:/usr/bin:/bin', 'HOME'=>dirname($this->key), 'LANG'=>'C.UTF-8',
            'GIT_CONFIG_NOSYSTEM'=>'1', 'GIT_CONFIG_GLOBAL'=>'/dev/null', 'GIT_TERMINAL_PROMPT'=>'0',
            'GIT_ATTR_NOSYSTEM'=>'1', 'GIT_NO_REPLACE_OBJECTS'=>'1'];
        // Nur Working-Tree-Schreiboperationen benötigen eine offene umask.
        // Git verwaltet Metadaten weiterhin mit privaten Rechten.
        $writesWorktree = in_array($args[0] ?? '', ['checkout', 'merge', 'reset', 'restore'], true)
            || (($args[0] ?? '') === 'stash' && ($args[1] ?? '') === 'push');
        if ($writesWorktree) {
            array_push($base, '-c', 'core.sharedRepository=0600');
        }
        $previousUmask = umask($writesWorktree ? 0000 : 0077);
        try {
            $p = proc_open(array_merge($base, $args), [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, $this->work, $env);
        } finally {
            umask($previousUmask);
        }
        if (!is_resource($p)) throw new Fault('GIT_FAILED', 'Cannot start Git');
        fclose($pipes[0]); stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
        $out = ''; $err = ''; $errSize = 0; $exit = -1; $end = microtime(true)+60;
        try {
            do {
                $out .= stream_get_contents($pipes[1]);
                $chunk = stream_get_contents($pipes[2]);
                $errSize += strlen($chunk);
                $err .= substr($chunk, 0, max(0, 65536-strlen($err)));
                if (strlen($out)>$maxBytes || $errSize>1048576) throw new Fault('TOO_LARGE', 'Git output limit exceeded');
                $status = proc_get_status($p);
                if (!$status['running']) { $exit = $status['exitcode']; break; }
                if (microtime(true)>$end) throw new Fault('TIMEOUT', 'Git timed out; inspect workspace and remote before another write');
                usleep(10000);
            } while (true);
            $out .= stream_get_contents($pipes[1]);
            $err .= substr(stream_get_contents($pipes[2]), 0, max(0, 65536-strlen($err)));
            if (strlen($out)>$maxBytes) throw new Fault('TOO_LARGE', 'Git output limit exceeded');
        } finally {
            $status = proc_get_status($p);
            if ($status['running']) { proc_terminate($p, 9); }
            fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
        }
        if ($exit !== 0) {
            // SECURITY: classify diagnostics locally; never return raw stderr, keys or command lines.
            $code = 'GIT_FAILED'; $message = 'Git operation failed; inspect server configuration and workspace status';
            $patterns = [
                'SSH_KEY_INVALID'=>['~invalid format|error in libcrypto|bad permissions|unprotected private key|incorrect passphrase~i', 'SSH private key is invalid, encrypted or has unsafe permissions; check the service secret'],
                'SSH_HOST_KEY_FAILED'=>['~host key verification failed|remote host identification has changed~i', 'SSH host key verification failed; verify the server against known_hosts'],
                'SSH_AUTH_FAILED'=>['~permission denied \(publickey|no supported authentication methods~i', 'SSH authentication failed; check the service key and repository permissions'],
                'REPOSITORY_UNAVAILABLE'=>['~repository .*not found|repository not found|does not appear to be a git repository|access denied~i', 'Repository does not exist or is not accessible to the service key'],
                'REMOTE_UNREACHABLE'=>['~could not resolve hostname|connection timed out|connection refused|no route to host|network is unreachable|connection reset|connection closed~i', 'Git remote cannot be reached; check DNS, network and SSH service'],
                'BRANCH_NOT_FOUND'=>['~couldn.t find remote ref|remote branch .* not found~i', 'Requested branch does not exist on the remote'],
                'PUSH_REJECTED'=>['~\[rejected\]|\[remote rejected\]|pre-receive hook declined~i', 'Remote rejected the push; check newer commits, branch protection and server hooks'],
                'IO_ERROR'=>['~no space left on device|read-only file system|disk quota exceeded|permission denied~i', 'Git cannot access storage; check free space, quota and filesystem permissions'],
            ];
            foreach ($patterns as $kind=>[$pattern,$description]) {
                if (preg_match($pattern,$err)) { $code=$kind; $message=$description; break; }
            }
            throw new Fault($code, $message, ['exitCode'=>$exit]);
        }
        return $out;
    }
    public function initialize(string $branch, bool $empty = false): void
    {
        $this->run(['init', '--bare', $this->gitDir]);
        $this->run(['config', 'core.bare', 'false']);
        $this->run(['config', 'core.worktree', $this->work]);
        $this->run(['remote', 'add', 'origin', $this->origin]);
        if ($empty) { $this->run(['symbolic-ref', 'HEAD', 'refs/heads/'.$branch]); return; }
        $this->run(['fetch', '--no-tags', 'origin', '+refs/heads/'.$branch.':refs/remotes/origin/'.$branch]);
        $this->run(['checkout', '-b', $branch, 'refs/remotes/origin/'.$branch]);
    }
    public function pull()
    {
        $this->assertNoPendingPullStash();
        $branch = trim($this->run(['symbolic-ref', '--short', 'HEAD']));
        $this->fetchBranch($branch);
        $this->integrateRemote('refs/remotes/origin/'.$branch);
    }

    private function fetchBranch(string $branch): void
    {
        $this->run(['fetch', '--no-tags', 'origin', '+refs/heads/'.$branch.':refs/remotes/origin/'.$branch]);
    }

    /**
     * Integrate a fetched revision without committing the working draft.
     * Local edits win conflicts; independent remote edits are retained.
     *
     * Example: $git->integrateRemote('refs/remotes/origin/main');
     * @param string $source Trusted local reference to the fetched revision.
     * @throws Fault If integration or safe restoration fails.
     * @see self::pull()
     */
    public function integrateRemote(string $source): void
    {
        $this->assertNoPendingPullStash();
        $stash = null;
        if ($this->run(['status', '--porcelain=v1', '-z']) !== '') {
            if ($this->getRev() === '' || $this->run(['ls-files', '--unmerged', '-z']) !== '') {
                throw new Fault('CONFLICT', 'Cannot stash draft without a valid index base');
            }

            // Include new files in the stash tree for ordinary add/add merges.
            $this->run(['add', '--all', '--', '.']);
            if ($this->run(['status', '--porcelain=v1', '-z']) !== '') {
                $this->run(['stash', 'push', '--include-untracked', '--message', self::PULL_STASH_MESSAGE]);
                $stash = $this->pendingPullStash();
                if ($stash === null) {
                    throw new Fault('CONFLICT', 'Cannot verify pull recovery stash');
                }
            }
        }

        // Restore the draft even if remote integration fails.
        try {
            $this->mergeOurs($source);
        } catch (Fault $failure) {
            if ($stash !== null) {
                $this->restorePullStash($stash);
            }
            throw $failure;
        }

        if ($stash !== null) {
            $this->restorePullStash($stash);
        }
    }

    private function pendingPullStash(): ?string
    {
        $stash = trim($this->run(['for-each-ref', '--format=%(objectname)', 'refs/stash']));
        if ($stash === '') {
            return null;
        }
        $branch = trim($this->run(['symbolic-ref', '--short', 'HEAD']));
        $subject = trim($this->run(['show', '-s', '--format=%s', $stash]));

        return $subject === 'On ' . $branch . ': ' . self::PULL_STASH_MESSAGE ? $stash : null;
    }

    private function assertNoPendingPullStash(): void
    {
        if ($this->pendingPullStash() !== null) {
            throw new Fault('CONFLICT', 'Previous pull draft is still in recovery stash; recover it or explicitly purge changes');
        }
    }

    private function restorePullStash(string $stash): void
    {
        try {
            // Stash apply has no -X option. A stash is a merge commit whose
            // first parent is the old HEAD. A no-commit merge uses its tree
            // and selects the draft (theirs) on conflicting changes.
            $this->mergePreferred($stash, false, false);
            $this->run(['reset', '--mixed', 'HEAD']);
            if ($this->pendingPullStash() !== $stash) {
                throw new Fault('CONFLICT', 'Pull recovery stash changed unexpectedly');
            }
            $this->run(['stash', 'drop', 'stash@{0}']);
        } catch (Fault $failure) {
            throw new Fault('CONFLICT', 'Could not restore pull draft; recovery stash retained', [
                'cause' => ['code' => $failure->kind, 'message' => $failure->getMessage()],
            ]);
        }
    }

    /** Merge remote changes, preferring this workspace at conflicting paths. */
    public function mergeOurs(string $source): void
    {
        $this->mergePreferred($source, true, true);
    }

    private function mergePreferred(string $source, bool $ours, bool $commit): void
    {
        try {
            $args = ['merge', '--no-edit', '--no-gpg-sign', '--no-overwrite-ignore',
                '-X', $ours ? 'ours' : 'theirs'];
            if (!$commit) {
                array_push($args, '--no-commit', '--no-ff');
            }
            try {
                $this->run([...$args, $source]);
            } catch (Fault $failure) {
                if ($failure->kind !== 'GIT_FAILED') {
                    throw $failure;
                }
                $unmerged = $this->run(['ls-files', '--unmerged', '-z']);
                if ($unmerged === '') {
                    throw $failure;
                }

                // Resolve modify/delete conflicts by choosing the local side.
                $paths = [];
                foreach (explode("\0", rtrim($unmerged, "\0")) as $entry) {
                    [$header, $path] = explode("\t", $entry, 2);
                    Storage::relative($path);
                    $paths[$path][(int) substr($header, -1)] = true;
                }
                foreach ($paths as $path => $stages) {
                    if (!isset($stages[1]) || isset($stages[2], $stages[3])) {
                        // Do not discard unrelated files to resolve ambiguous
                        // rename or directory/file conflicts.
                        throw $failure;
                    }
                    $literal = ':(literal)' . $path;
                    if (isset($stages[$ours ? 2 : 3])) {
                        $this->run(['checkout', $ours ? '--ours' : '--theirs', '--', $literal]);
                        $this->run(['add', '--', $literal]);
                    } else {
                        $this->run(['rm', '-f', '--', $literal]);
                    }
                }
                if ($this->run(['ls-files', '--unmerged', '-z']) !== '') {
                    throw $failure;
                }
                if ($commit) {
                    $this->run(['commit', '--no-edit', '--no-gpg-sign']);
                }
            }
        } catch (Fault $failure) {
            try {
                $this->run(['merge', '--abort']);
            } catch (Fault) {
                // No merge state may exist if Git rejected the operation.
            }
            throw new Fault('MERGE_FAILED', 'Merge could not be completed; inspect workspace status', [
                'cause' => ['code' => $failure->kind, 'message' => $failure->getMessage()],
            ]);
        }
    }

    public function push()
    {
        $this->assertNoPendingPullStash();
        $branch = trim($this->run(['symbolic-ref', '--short', 'HEAD']));
        // Preserve remote history and non-conflicting changes. For each
        // competing update, merge with the local side winning conflicts.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->fetchBranch($branch);
            $this->mergeOurs('refs/remotes/origin/'.$branch);
            try {
                $this->run(['push', 'origin', 'HEAD:refs/heads/'.$branch]);
                return;
            } catch (Fault $failure) {
                if ($failure->kind !== 'PUSH_REJECTED' || $attempt === 2) {
                    throw $failure;
                }
            }
        }
    }

    /**
     * Commits staged working-tree changes with a per-command Git identity.
     * The identity is not written to Git configuration and never affects push.
     *
     * Example: $git->commit('Update', 'Jane Doe', 'jane@example.com');
     *
     * @param string $message Non-empty commit message.
     * @param ?string $authorName Optional author/committer name.
     * @param ?string $authorEmail Optional author/committer email.
     * @return void
     * @see \Phore\VCS\Git\GitRepository::commit()
     */
    public function commit(string $message, ?string $authorName = null, ?string $authorEmail = null)
    {
        $this->assertNoPendingPullStash();
        if ($this->run(['ls-files', '--unmerged', '-z']) !== '') {
            throw new Fault('CONFLICT', 'Cannot commit an unresolved index');
        }
        $this->run(['add', '--all', '--', '.']);
        if ($this->run(['diff', '--cached', '--name-only']) === '') {
            return;
        }

        // Die Identität gilt ausschließlich für dieses Git-Command.
        $args = [];
        if ($authorName !== null && $authorEmail !== null) {
            $args = ['-c', 'user.name=' . $authorName, '-c', 'user.email=' . $authorEmail];
        }
        $this->run([...$args, 'commit', '--no-gpg-sign', '-m', $message]);
    }
    /**
     * Status für die öffentliche Repository-API: uncommittete Dateien oder
     * lokale Commits, die noch nicht zum Remote-Branch gepusht wurden.
     *
     * @return bool true bei lokalen Änderungen oder unveröffentlichten Commits
     * @see self::commit()
     */
    public function hasUnpushedChanges(): bool
    {
        if ($this->pendingPullStash() !== null || $this->run(['status', '--porcelain=v1', '-z']) !== '') {
            return true;
        }

        // Unborn Branches enthalten noch keine lokalen Commits.
        if ($this->getRev() === '') {
            return false;
        }

        $branch = trim($this->run(['symbolic-ref', '--short', 'HEAD']));
        $remoteRef = 'refs/remotes/origin/' . $branch;
        $remoteExists = $this->run(['for-each-ref', '--format=%(objectname)', $remoteRef]) !== '';
        $args = ['rev-list', '--count', 'HEAD'];
        if ($remoteExists) {
            $args[] = '--not';
            $args[] = $remoteRef;
        }

        return (int) trim($this->run($args)) > 0;
    }

    /**
     * Liest höchstens 50 Commits als SDK-kompatible, strukturierte Metadaten.
     *
     * @return list<array{id:string,message:string,timestamp:string,branch:string}>
     * @see self::getBranches()
     */
    public function getHistory(string $branch, ?string $ref = null): array
    {
        $ref ??= 'HEAD';
        if ($this->getRev() === '') {
            return [];
        }

        $raw = $this->run(['log', '-z', '-n', '50', '--format=%H%x00%s%x00%cI', $ref]);
        $fields = explode("\0", rtrim($raw, "\0"));
        $entries = [];
        for ($i = 0; $i + 2 < count($fields); $i += 3) {
            $entries[] = [
                'id' => $fields[$i],
                'message' => $fields[$i + 1],
                'timestamp' => $fields[$i + 2],
                'branch' => $branch,
            ];
        }

        return $entries;
    }

    /**
     * Gibt lokale Branches mit ihrem letzten Commit zurück.
     *
     * @return list<array{name:string,latestCommit:array|null}>
     * @see self::getHistory()
     */
    public function getBranches(): array
    {
        $names = trim($this->run(['for-each-ref', '--format=%(refname:short)', 'refs/heads']));
        if ($names === '') {
            return [];
        }

        $branches = [];
        foreach (explode("\n", $names) as $name) {
            $branch = Storage::branch($name);
            $history = $this->getHistory($branch, 'refs/heads/' . $branch);
            $branches[] = ['name' => $branch, 'latestCommit' => $history[0] ?? null];
        }

        return $branches;
    }

    /**
     * Required by the phore/vcs repository interface.
     * Returns the current Git working-tree changes without a savepoint file.
     *
     * @return list<array{0:string,1:string}>
     * @see \Phore\VCS\VcsRepository::getChangedFiles()
     */
    public function getChangedFiles(): array
    {
        $output = $this->run(['status', '--porcelain=v1', '-z', '--no-renames']);
        if ($output === '') {
            return [];
        }

        $changes = [];
        foreach (explode("\0", rtrim($output, "\0")) as $entry) {
            $changes[] = [trim(substr($entry, 0, 2)), substr($entry, 3)];
        }

        return $changes;
    }

    /**
     * Lists net working-tree changes relative to a commit or local origin tracking ref.
     * @return array{added:list<string>,modified:list<string>,deleted:list<string>}
     * @throws Fault If Git cannot compare the working tree.
     * @see self::hasUnpushedChanges()
     */
    public function getChangesSincePush(string $branch, ?string $base = null, ?string $target = null): array
    {
        // Ohne bisherigen Remote-Stand wird gegen den leeren Tree verglichen.
        if ($base === null) {
            $base = $this->getPublishedRevision($branch) ?? '';
        }
        if ($base === '') {
            $base = trim($this->run(['hash-object', '-t', 'tree', '/dev/null']));
        }

        // Diff gegen den Remote-Stand umfasst Index und Working Tree.
        $args = ['diff', '--name-status', '-z', '--no-renames', '--no-ext-diff', '--no-textconv', $base];
        if ($target !== null) {
            $args[] = $target;
        }
        $raw = $this->run([...$args, '--']);
        $fields = explode("\0", rtrim($raw, "\0"));
        $changes = [];
        for ($i = 0; $i + 1 < count($fields); $i += 2) {
            $changes[$fields[$i + 1]] = match ($fields[$i]) {
                'A' => 'added',
                'D' => 'deleted',
                default => 'modified',
            };
        }

        // Git diff kennt keine untracked Dateien; diese separat ergänzen.
        if ($target === null) {
            $untracked = $this->run(['ls-files', '--others', '--exclude-standard', '-z']);
            foreach (explode("\0", rtrim($untracked, "\0")) as $path) {
                if ($path === '') {
                    continue;
                }
                $changes[$path] = ($changes[$path] ?? null) === 'deleted' ? 'modified' : 'added';
            }
        }

        ksort($changes, SORT_STRING);
        $result = ['added' => [], 'modified' => [], 'deleted' => []];
        foreach ($changes as $path => $kind) {
            $result[$kind][] = (string) $path;
        }

        return $result;
    }

    /**
     * Reads a blob directly from the Git object database, never the worktree.
     * @param string $path Validated repository-relative path.
     * @param string $ref Resolved commit object ID.
     * @return string|null Original bytes, or null if absent from the valid revision.
     * @throws Fault If the revision or file cannot be read.
     * @see self::getHistory()
     */
    public function readCommittedFile(string $path, string $ref): ?string
    {
        // Validate the tree separately: invalid revisions must never look like missing files.
        $this->run(['cat-file', '-e', $ref . '^{tree}']);
        if ($this->run(['ls-tree', '-z', $ref, '--', ':(literal)' . $path]) === '') {
            return null;
        }
        try {
            return $this->run(['cat-file', 'blob', $ref . ':' . $path]);
        } catch (Fault $e) {
            if ($e->kind === 'GIT_FAILED') {
                throw new Fault('GIT_FAILED', 'Cannot read committed file: ' . $path . ' at ' . $ref);
            }
            throw $e;
        }
    }

    /** Last known published commit; null means this branch has never been published. */
    public function purgeChanged(string $branch): void
    {
        $revision = $this->getPublishedRevision($branch);
        if ($revision === null) throw new Fault('GIT_FAILED', 'Cannot discard changes without a published base.');
        $this->run(['cat-file', '-e', $revision . '^{commit}']);
        $this->run(['reset', '--hard', $revision]);
        // Never use -x: ignored dependencies and local configuration must survive.
        $this->run(['clean', '-fd']);
        if ($this->pendingPullStash() !== null) {
            $this->run(['stash', 'drop', 'stash@{0}']);
        }
    }

    /**
     * Restore exactly one regular file to the published tree without moving HEAD.
     * @param string $branch Checked-out branch.
     * @param string $path Validated repository-relative filename.
     * @throws Fault If the published base is unavailable or another path would be affected.
     * @see self::purgeChanged()
     */
    public function purgeFile(string $branch, string $path): void
    {
        $this->assertNoPendingPullStash();
        $revision = $this->getPublishedRevision($branch);
        if ($revision === null) {
            throw new Fault('GIT_FAILED', 'Cannot restore file without a published base: ' . $path);
        }
        $this->run(['cat-file', '-e', $revision . '^{commit}']);
        $literal = ':(literal)' . $path;

        // Weder Verzeichnisse noch Symlinks oder verschachtelte Checkouts bearbeiten.
        $cursor = $this->work;
        $parts = explode('/', $path);
        foreach ($parts as $index => $part) {
            $cursor .= '/' . $part;
            clearstatcache(true, $cursor);
            $last = $index === count($parts) - 1;
            if (is_link($cursor) || (file_exists($cursor) && ($last ? !is_file($cursor) : !is_dir($cursor)))
                || (!$last && (file_exists($cursor . '/.git') || is_link($cursor . '/.git')))) {
                throw new Fault('INVALID_PATH', 'Cannot safely restore file: ' . $path);
            }
        }

        // Ein literaler Pathspec kann auch Verzeichnisinhalte auswählen.
        // Verhindere vor dem Restore jeden Datei-/Verzeichniskonflikt im Index.
        $tracked = false;
        foreach (explode("\0", $this->run(['ls-files', '-z'])) as $entry) {
            if ($entry === $path) {
                $tracked = true;
            } elseif ($entry !== '' && (str_starts_with($entry, $path . '/') || str_starts_with($path, $entry . '/'))) {
                throw new Fault('CONFLICT', 'Restoring file would affect another indexed path: ' . $entry);
            }
        }
        $published = $this->run(['ls-tree', '-z', $revision, '--', $literal]);
        if ($published !== '' && !preg_match('/^100(?:644|755) blob [0-9a-f]+\t/', $published)) {
            throw new Fault('INVALID_PATH', 'Published path is not a regular file: ' . $path);
        }

        // Index und Working Tree nur für die gewählte Datei zurücksetzen.
        if ($published !== '' || $tracked) {
            $this->run(['restore', '--source=' . $revision, '--staged', '--worktree', '--', $literal]);
        } elseif (file_exists($cursor)) {
            // Untracked Dateien dürfen nur entfernt werden, wenn sie nicht ignoriert sind.
            if ($this->run(['ls-files', '--others', '--exclude-standard', '-z', '--', $literal]) !== $path . "\0") {
                throw new Fault('INVALID_PATH', 'Cannot discard ignored or unrelated file: ' . $path);
            }
            $this->run(['clean', '-f', '--', $literal]);
        }
    }

    public function getPublishedRevision(string $branch): ?string
    {
        $ref = 'refs/remotes/origin/' . Storage::branch($branch);
        $revision = trim($this->run(['for-each-ref', '--format=%(objectname)', $ref]));
        return $revision === '' ? null : $revision;
    }

    public function getRev(): string
    {
        // A newly created repository has an unborn branch and no commit yet.
        $branch = trim($this->run(['symbolic-ref', '--short', 'HEAD']));
        return trim($this->run(['for-each-ref', '--format=%(objectname)', 'refs/heads/'.$branch]));
    }
    public function getLocalRepoPath(): string { return $this->work; }
}
