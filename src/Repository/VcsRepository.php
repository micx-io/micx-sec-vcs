<?php
declare(strict_types=1);

namespace Micx\Vcs\Repository;

use Micx\Vcs\Dto\BranchInfo;
use Micx\Vcs\Dto\ChangeSet;
use Micx\Vcs\Dto\LogEntry;

interface VcsRepository
{
    /**
     * Prüft die Erreichbarkeit des Backends ohne Repository-Checkout.
     * Mock-Repositories antworten sofort mit true.
     *
     * Beispiel: $online = $repo->ping(5.0);
     *
     * @param float $timeout Maximale RPC-Wartezeit in Sekunden, Standard 5.
     * @return bool true bei erfolgreicher Ping-Antwort
     * @see self::pull()
     */
    public function ping(float $timeout = 5.0): bool;

    /** Absolute application-visible directory holding this repository's files. */
    public function getDirectory(): string;

    /**
     * Ensure checkout exists or refresh it, preserving uncommitted drafts.
     * Local contents win conflicts. Never commits the draft or pushes.
     * The legacy message parameter is accepted but ignored.
     */
    public function pull(string $message = 'Save local changes before pull'): void;

    /**
     * Pull remote changes, then commit and publish the resulting local draft.
     * Local changes win conflicts.
     * Example: $repo->sync();
     * @see self::pull()
     * @see self::push()
     */
    public function sync(): void;

    /**
     * Sets the author and committer identity for subsequent commits on this handle.
     * The change is local to the SDK handle; it does not trigger a worker RPC.
     *
     * Example: $repo->setCommitUser('Jane Doe', 'jane@example.com');
     *
     * @param string $name Non-empty Git commit name.
     * @param string $email Non-empty Git commit email address.
     * @return void
     * @throws \InvalidArgumentException If the identity is invalid.
     * @see self::commit()
     */
    public function setCommitUser(string $name, string $email): void;

    /** Record working tree changes without publishing them. */
    public function commit(string $message = 'Update workspace'): void;

    /**
     * Commit and publish changes without force push. With null, publish all
     * changes using local conflict preference. With a path, publish only
     * that file's current contents (or deletion), excluding other local
     * changes and unpublished commits. A competing remote edit to the
     * selected file requires a pull before retrying.
     * Example: $repo->push('Update homepage', path: 'docs/index.md');
     * @param string $message Commit message.
     * @param string|null $path Exact repository-relative file, or null for all changes.
     * @return void
     * @throws \Micx\Vcs\Exception\VcsException On failure, conflict or scoped mock operation.
     * @see self::commit()
     */
    public function push(string $message = 'Update workspace', ?string $path = null): void;

    /**
     * Discard changes since the last known published state. With null, discard
     * all non-ignored changes and local commits. With a path, restore only
     * that file or remove it if unpublished; other files, local commits and
     * the remote branch remain untouched. Mock backends reject scoped purges.
     * Example: $repo->purgeChanged('docs/index.md');
     * @param string|null $path Exact repository-relative file, or null for all changes.
     * @return void
     * @throws \Micx\Vcs\Exception\VcsException If changes cannot be safely restored.
     * @see self::getChangedFiles()
     */
    public function purgeChanged(?string $path = null): void;

    /** True for dirty files OR committed changes not yet published. */
    public function hasUnpushedChanges(): bool;

    /**
     * Reads exact committed file bytes without changing the checkout or index.
     * HEAD refers to the local commit; a tag or full commit hash selects history.
     * Missing local tags can be fetched from origin. Both mocks return a fixed
     * '[MOCK MODE - Generated Original Content]' placeholder instead of historical
     * bytes. Use the current working tree content as the editing baseline in mocks.
     *
     * Example: $content = $repo->getFile('index.html', 'v1.0.0');
     * @param string $path Repository-relative file path.
     * @param string|null $revision HEAD, tag, full commit hash; null selects the last known published state.
     * @return string|null Original bytes, or a synthetic placeholder in mocks;
     *                     null if the file did not exist at a real revision.
     * @throws \Micx\Vcs\Exception\VcsException If unavailable or the RPC fails.
     * @see self::getHistory()
     */
    public function getFile(string $path, ?string $revision = 'HEAD'): ?string;

    /**
     * Compares a selected revision or last known pushed state with the working tree or another revision.
     * Includes untracked (non-ignored) files and locally committed changes.
     * Missing tags may be fetched; never commits, stages or changes the working tree.
     * @param ?string $revision Null for origin branch, otherwise HEAD, tag or full local commit hash.
     * @param ?string $targetRevision Null for current working tree, otherwise HEAD, tag or full local commit hash.
     *
     * Example: foreach ($repo->getChangedFiles() as $change) { echo $change->filename; }
     * @return list<ChangeSet> One entry per file with a relative filename and change type.
     * @throws \Micx\Vcs\Exception\VcsException If the comparison is unavailable.
     * @see self::hasUnpushedChanges()
     */
    public function getChangedFiles(?string $revision = null, ?string $targetRevision = null): array;

    /** @return list<LogEntry> Most recent commits first. */
    public function getHistory(): array;

    /** @return list<BranchInfo> */
    public function getBranches(): array;
}
