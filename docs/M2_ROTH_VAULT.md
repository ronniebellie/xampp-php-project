# M2 Roth local encrypted vault

Development milestone. Production deployment, production migration, record deletion, and `bbanion@msn.com` activation are not authorized by this note.

## Dependency

- Library: hash-wasm 4.13.0
- License: MIT
- Hosted file: `js/lib/hash-wasm-4.13.0/argon2.umd.min.js`
- Use: Argon2id wrapping of the vault data key
- Settings: memory 19456 KiB, iterations 2, parallelism 1, hash length 32 bytes
- Record encryption: AES-256-GCM through the browser Web Crypto API
- No custom cipher, MAC, or KDF

## Behavior

- Roth save, load, compare, and delete use the local vault.
- New Roth saves do not fall back to `api/save_scenario.php`.
- Ordinary `api/load_scenarios.php?calculator_type=roth-conversion` returns HTTP 410.
- Ordinary Roth deletes return HTTP 410 and leave the server row in place.
- Later migration, if separately approved, uses `api/migrate_roth_scenarios.php`. That route stays disabled unless `vault.roth_migration_enabled` or `RB_ROTH_MIGRATION_ENABLED=1` is set. It returns only the signed-in subscriber’s own Roth records.
- Lock, idle timeout, logout, and account switch clear the in-memory key and remove decrypted scenario lists and comparisons. Values currently typed into the calculator remain visible.
- Idle time follows deliberate trusted user activity. Vault reads, rendering, polling, and script-generated events do not extend the idle deadline. The vault checks elapsed idle time before vault operations and when the page returns from the background or suspension, and locks before showing decrypted records if the deadline has passed.
- A lock, logout, or account switch cancels any unlock, recovery, creation, restore, save, delete, or export that is still running. When that operation finishes, it cannot restore the previous key or decrypted records.
- Backup restore is available when no vault exists and while a vault is locked.
- Restore accepts either the backup passphrase or the backup recovery key.
- If no vault exists, a successful restore installs the backup vault and its credentials.
- If a vault already exists and is locked, restore first tries the backup secret against that vault. If the credentials differ, the subscriber enters the existing vault passphrase or recovery key. Records are merged, and the existing vault credentials stay in place. A wrong backup secret does not change storage.
- Restore opens the complete backup before writing. A wrong secret, malformed file, or failed open leaves storage unchanged and does not create a vault.
- Saves, deletes, imports, and vault creation take an exclusive browser lock and a revision check so two tabs cannot overwrite each other’s records.
- Backup import is non-destructive. Duplicate records are skipped. A same-name record with different contents is imported under a renamed label. Existing vault records are kept.

## Still outside this milestone

- Roth PDF and CSV exports
- Prefilled calculator URLs
- Legacy readable Roth rows and backups
- Other calculators, Journey, Budget, and advisor scenario tables
- Site-wide financial privacy
