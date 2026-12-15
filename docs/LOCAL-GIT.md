# Local Git checkpoints and recovery

The working repository is `C:\Dev\onzite-payments`. The separate bare mirror is `C:\Dev\Onzite-Payments-backup.git`. It stores Git objects and refs without a checked-out copy. Pushes from the mirror are disabled. Keep a second copy off the computer for disk failure.

## Review a local checkpoint

```powershell
Set-Location C:\Dev\onzite-payments
git status --short --branch
git log -3 --oneline
git show --stat 20109b1
```

For future checkpoints, inspect the changes and stage only the intended files. For example, for a documentation-only change to this guide, use the following commands.

```powershell
git add -- docs/LOCAL-GIT.md
git diff --cached --check
git diff --cached
git commit -m "Update local Git recovery instructions"
```

The commit stays local until pushed. Use the existing development branch for this project.

```powershell
git push origin HEAD:codex/payments-suite-naming
```

## Refresh the existing mirror from GitHub

```powershell
$mirror = 'C:\Dev\Onzite-Payments-backup.git'
git -C $mirror fetch origin
git -C $mirror fsck --full
git -C $mirror show-ref
git -C $mirror ls-remote --refs origin
```

Compare each remote ref with its local hash. The mirror fetches all advertised refs and can replace a branch tip after a force push. Keep dated bundles as independent snapshots. To include local commits before a push, create a bundle from the working repository. The following example writes to the local backup folder. Copy the bundle to a separate drive afterwards.

```powershell
Set-Location C:\Dev\onzite-payments
$bundle = "C:\Dev\Onzite-Payments-$(Get-Date -Format yyyyMMdd-HHmmss).bundle"
git bundle create $bundle HEAD --branches --tags --remotes=origin
git bundle verify $bundle
```

## Restore to a new folder

To restore the local RC5 snapshot, use the bundle as the clone source in place of the mirror path. Choose a new empty destination.

```powershell
git clone --no-local --branch codex/payments-suite-naming C:\Dev\Onzite-Payments-backup.git C:\Dev\Onzite-Payments-restored
git -C C:\Dev\Onzite-Payments-restored remote set-url origin https://github.com/joew365/Onzite-Payments.git
git -C C:\Dev\Onzite-Payments-restored log -1 --oneline
```

Git does not back up uncommitted changes, ignored ZIPs, WordPress data, credentials, GitHub issue discussions or release downloads. Back those up separately as appropriate. For a WordPress database restore, follow the [payment recovery procedure](DEVELOPER.md#restore-and-recovery-checks) before resuming checkout.
