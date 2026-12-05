# Owner account of the projects

> **WARNING:**
> - **Never delete, disable or transfer the service account** (default `cde`). It owns the files of **every** project: deleting it deletes the files; disabling it hides the projects from the members.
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

The lock that prevents deleting the service account and the project files will be delivered in step 1.10. Until then, the app does not prevent that deletion: follow the warning at the top of this guide.
