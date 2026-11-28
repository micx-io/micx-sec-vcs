# Project agent instructions

## Shared-volume permissions

All file operations creating or replacing shared workspace data on
`CONF_DATA_DIR` must produce world-readable and world-writable paths,
independent of the process UID/GID and inherited umask: regular files
`0666`, executable files and directories `0777`. Shared VCS lock files
use `0666`, and the lock directory uses `01777` (sticky bit).
Apply permissions to atomic replacements as well, and restore temporary
umask changes immediately. Report failures with the affected path.
Do not recursively chmod existing checkouts or follow symbolic links.
Private Git metadata (`.git`) and SSH credentials are security-sensitive
exceptions and must retain restrictive permissions. The shared volume
is intended for trusted processes only.

Mock locks and mock snapshots are disposable and must be stored outside
the data share and checkout, in the PHP temporary directory (normally
`/tmp`). They may be lost on container restart. Real Git workspace locks
must remain on the shared volume for cross-worker synchronization.
