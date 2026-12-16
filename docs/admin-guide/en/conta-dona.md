# Owner account of the projects

> **WARNING:**
> - **Never delete, disable or transfer the service account** (default `cde`). It owns the files of **every** project: deleting it deletes the files; disabling it hides the projects from the members.
> - **While the `bimcde` app is disabled, the account is NOT protected.** The deletion lock is part of the app; Nextcloud offers no way to protect an account while the app is off. In that window (for example after a crash, or when a Nextcloud upgrade disables the app), **do not delete users, do not run inactive-account cleanups** (User retention, LDAP, scripts) and re-enable the app as soon as possible (`occ app:enable bimcde`). When it is disabled, the app writes `app.disabled` to the audit trail and a **critical** message to the log (Administration › Logging). See section 7.2.
> - **Before upgrading** Nextcloud or the app, back up the database, the data and `config.php`, **together**, and test the restore. Backing up or restoring only part of them does not work.

## 1. What the account is

The service account stores the files of every project, in the folder `CDE/<CODE>` in its home. People do not enter that folder: access reaches each person through shares and `bimcde-*` groups that the app manages, and it appears as a mount in each member's home.

- The default user ID is `cde`. It is stored in the app configuration (`service_account`).
- The account **stays enabled**. Disabling it hides the projects, so the app never does that.
- The account **is not a participant** in any project and must not be used to sign in.

## 2. How to protect it

Run, as the web server user:

```
sudo -u www-data php occ bimcde:service-account:harden
```

The command does the following:

1. replaces the password with a random 64-character password and **discards** it: it is not shown or stored, and it cannot be recovered;
2. removes the e-mail address of the account;
3. revokes all tokens of the account (app passwords and sessions);
4. adds the account to the list of protected accounts (`protected_accounts`), which blocks its login;
5. records a fingerprint of the password and the last-login time, so the setup check can detect a later change.

The command can be repeated safely. It does not disable the account.

After the protection, an hourly job (`RevokeProtectedTokensJob`) revokes again any token that has appeared.

## 3. What the login block covers and what it does not

**Covers:** login attempts with the protected account through the web form, Basic auth (with password or app password), `Authorization: Bearer`, the "remember me" cookie and login flow v2. The refusal happens before the password is checked, so the response is the same whether the password is right or wrong.

**Does not cover:**

- **AppAPI ExApps:** they act as any user, without going through the login. The setup check warns if `app_api` is enabled.
- **`occ`** and direct access to disk or database. Whoever has access to the server has full power.
- **Disabled app:** the blocks stop working. What remains is the discarded password and the revoked tokens.
- **Token creation:** it is not possible to prevent a token from being created (`occ user:auth-tokens:add`, webhooks). The block makes the token useless for signing in, and the job deletes it.

**Response codes:** the refusal returns a different code per channel. WebDAV always returns 503; the web form and OCS return 401, 500 or 503. If your monitoring alerts on these codes, adjust it so that attempts against this account are not treated as server failures.

**Log:** each refused attempt creates the entry `account.login_blocked` in the audit trail, at most one per minute for each account.

**Delay:** a change to `protected_accounts` can take up to 3 seconds to apply on the web server, because of the local cache of the app configuration.

## 4. How to verify

- `sudo -u www-data php occ setupchecks`: look for the check **"CDE BIM: service account and data retention"**, in the security category. The same check appears in Administration › Overview.
- `sudo -u www-data php occ user:auth-tokens:list cde`: the list must be empty.
- `sudo -u www-data php occ config:app:get bimcde protected_accounts`: the list must contain the protected account.

Do not sign in with the account to check it. Use the commands above.

## 5. If the setup check reports an error

| Message (summary) | What to do |
|---|---|
| The account does not exist | Restore it from the backup, together with the database. Do not create a new account with the same name without first assessing the consequences with your team. |
| The account is disabled | Re-enable it with `occ user:enable cde`, then run `occ bimcde:service-account:harden`. |
| Not a local account (backend other than `Database`) | The service account must be local. Check with your team how it was configured. |
| The account is in a group excluded from sharing | Remove it from that group in the sharing settings. Without this, the app cannot create the project shares. |
| The apps `files_versions` or `files_trashbin` are disabled | Enable them with `occ app:enable`. Without them, deleted or overwritten files cannot be recovered. |
| The password was changed after the protection, or there was a login after it | Treat it as an incident. **Before** running `harden` again, note the date of the last login and the audit trail, because the command records a new baseline, which erases that evidence. Then run `occ bimcde:service-account:harden`. |
| No baseline, or login not blocked | Run `occ bimcde:service-account:harden`. |
| Limited quota | Use `sudo -u www-data php occ user:setting cde files quota none`. With a quota, the projects stop accepting files when it fills up. |
| Trash bin or versions retention shorter than 30 days | Adjust `trashbin_retention_obligation` or `versions_retention_obligation` in `config.php`, with at least 30 days (for example, `auto` or `30, auto`). |
| AppAPI enabled | Assess whether the app is needed. An ExApp acts as any user and does not go through the login block. |
| Legacy project with the mask enabled | Update the app before the server, and migrate the project to the ISO structure (see [`occ.md`](occ.md)). |
| No backup restore test recorded, or the last one more than 180 days old | Run a restore test (section 7.4), then `occ bimcde:backup:mark-verified`. |
| Retention `auto` for the trash bin or versions | Set the recommended retention (section 7.6). |

After fixing the issue, run `occ setupchecks` again.

## 6. Sensitive project

A sensitive project does not accept new public links, e-mail shares, federated shares, or Teams, Talk or Deck shares inside the project folder. Sharing with users and groups of the server itself remains possible.

```
sudo -u www-data php occ bimcde:project:sensitive OBR1            # only shows
sudo -u www-data php occ bimcde:project:sensitive OBR1 --enable
sudo -u www-data php occ bimcde:project:sensitive OBR1 --disable
```

- Refused attempts appear in the project audit trail (`share.blocked_sensitive`), and the person sees a message explaining the refusal.
- When enabling the mode, the command **lists the external shares that already exist**. They are not removed automatically, and they can no longer be edited: they can only be deleted. Review the list and delete the ones that should not remain.
- If the check fails for any reason, the share is refused (fail-safe). If the folder of a sensitive project is not found, only that project is skipped (logged) and the setup check warns.
- Only shares with users and groups of the server itself pass; any other recipient type (including those created by other apps) is refused.
- The **direct download** link (`remote.php/direct/…`) of a file in the project is also refused.
- Known limits: the shares listed by the command cover user, group, link, e-mail and federated; check by hand, in the sharing settings, the Teams, Talk and Deck ones and links on folders **above** the project folder created before enabling the mode. Copying a sensitive legacy project into an ISO project (`migrate-legacy`) does **not** carry the sensitive mode: enable it again on the target project.

## 7. What the deletion lock covers

The lock prevents the service account and the accounts listed in `protected_accounts` from being deleted. Because the service account holds the files of all projects, deleting it would delete those files. The lock protects against mistakes; it does not replace the backup (section 7.4).

### 7.1 What the lock covers

- **Deletion through the users interface, the OCS provisioning API and `occ user:delete`.** The deletion of a protected account is aborted before any effect. The translated message is "This account holds the files of the CDE projects and is protected against deletion." In the OCS API the response is HTTP 403; `occ user:delete` fails; the users interface shows the error.
- **Protected accounts:** the service account is always protected. Others are protected when they are listed in `protected_accounts`. The account that owns any project (a legacy project registered with `import-legacy`) is also protected: deleting it would delete the project files.
- **Audit and alert:** each refused attempt is recorded in the audit trail (`account.deletion_blocked`), and Nextcloud administrators receive a notification.

The lock runs with the highest priority of the user deletion event, before the trash bin and file cleanup done by Nextcloud itself. When it aborts, nothing is deleted.

### 7.2 What the lock does not cover

- **Ownership transfer:** `occ files:transfer-ownership` of the owner account moves the data to another account; it does not delete it. There is no event before the fact, so the lock cannot stop it. The data still exists, and the file integrity check (`occ bimcde:integrity:verify`, also run daily; see [`../../integrity.md`](../../integrity.md)) detects the change: the files of the controlled areas are no longer found (`missing`).
- **Direct access to the disk or the database:** whoever has access to the server can delete files or records without going through Nextcloud.
- **Disabled `bimcde` app:** without the app, the lock no longer exists, and `occ user:delete cde` (or deleting it in the users page) **deletes the files of every project**. No mitigation is possible inside the app: Nextcloud only notifies loaded apps, and no core setting prevents deleting an account. What the app does is leave a trace: when it is disabled through the web interface or `occ app:disable`, it writes `app.disabled` to the audit trail (with who disabled it and the accounts left unprotected) and a critical message to the log. An automatic disable during a Nextcloud upgrade may not produce these records. While the app is disabled, the only protection is administrator discipline and the backup (section 7.4).
- **Deletions by external apps** that remove a user without going through `User::delete()`.
- **Deletion through an external backend** (LDAP or SAML). The owner account must be local; the setup check warns when it is not.

### 7.3 How to unlock a deletion

Use this procedure only when deleting the protected account is a decision that has been made and recorded. It is done only from the server terminal, in two steps:

```
sudo -u www-data php occ bimcde:protection:unlock <account> --reason "<reason>"
sudo -u www-data php occ bimcde:protection:confirm <code>
```

- `--reason` is mandatory and goes to the audit trail (`account.unlock_requested`). The confirmed unlock creates `account.deletion_allowed`.
- The first command prints a 12-character code. The server stores only the hash of the code.
- The second command confirms the code and allows the deletion for **10 minutes**.
- The unlock is valid for **one** deletion of that account. Any deletion attempt, successful or not, uses up the unlock.
- An unlock for another account, an expired unlock or an already used unlock has no effect.
- If the deletion is made through the web interface or the API (not `occ user:delete`), wait about 4 seconds after `confirm`: the web server keeps the app configuration in a local cache for 3 s.

After the deletion, or when the unlock expires, the lock applies again with no further command.

### 7.4 Backup and restore

The backup is mandatory and is the only protection against permanent loss of files.

- Back up the **database**, the **data directory** and **`config.php`** at the same time and keep the three together. A backup or restore of only one part does not work.
- Test the restore on a separate (disposable) instance, not on production. Repeat the test at least every 180 days.
- Before updating Nextcloud or the app, make the backup and confirm that it can be restored.
- After each successful restore test, record the date:

```
sudo -u www-data php occ bimcde:backup:mark-verified
```

The setup check "CDE BIM: backup restoration test" warns if no test was recorded or if the last one is more than 180 days old.

To recover a project folder that was deleted, see the restore section of the [runbook](../../runbook.md).

### 7.5 `bimcde-protegidos` group and User retention

- `occ bimcde:service-account:harden` creates the `bimcde-protegidos` group and adds the service account to it.
- If the **User retention** app (automatic removal of inactive accounts) is enabled, the setup check warns. Exclude the `bimcde-protegidos` group from that app's removal policy.
- The owner account must be local (section 5).

### 7.6 Retention of the trash bin and versions

- With `auto` retention, Nextcloud can delete trash bin items or versions of any age to free space. That is why the setup check warns when `trashbin_retention_obligation` or `versions_retention_obligation` is `auto` or has `auto` at one end.
- Recommended value for the trash bin, with at least 90 days and no purge for space:

```
sudo -u www-data php occ config:system:set trashbin_retention_obligation --value="90, 365"
```

- Do not set `trashbin_size` for the service account. With that value, the account's trash bin limit becomes that value, and a small value empties the trash bin of the projects.
- The versions policy must be set with the team, according to the project's document control.
- What a member deletes in a project goes to the service account's trash bin and also leaves a copy in the member's personal trash bin. That copy stays with the member even after they leave the team. This limitation is recorded and the decision about it is pending.
