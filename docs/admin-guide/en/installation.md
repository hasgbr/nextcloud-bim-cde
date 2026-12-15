# Installation

This guide installs BIM CDE (`bimcde`) from the **ready-made package** attached to every release. Nothing has to be compiled on the server.

## 1. Requirements

| Item | Requirement |
|---|---|
| Nextcloud | **35** (the app declares `min-version` and `max-version` 35) |
| PHP | 8.3 to 8.5 |
| Database | whatever your Nextcloud already uses (tested with PostgreSQL 16) |
| Core apps enabled | Files, Sharing (`files_sharing`), Versions (`files_versions`) and Deleted files (`files_trashbin`) |
| Background jobs | **system cron** every 5 minutes ("Cron" mode in Administration settings › Basic settings) |
| Storage | the files of every project live in the service account; plan the space (each revision becomes a copy) |

Before installing in production, **back up** the database, the data directory and `config.php` together (see [owner account](conta-dona.md), section 7.4).

## 2. Download the package

1. Open the project releases page: <https://github.com/hasgbr/nextcloud-bim-cde/releases>.
2. Under **Assets** of the version you want, download two files:
   - `bimcde-<version>.tar.gz` (the package);
   - `bimcde-<version>.tar.gz.sha256` (the checksum).
3. Verify the integrity, in the folder where you downloaded them:

```bash
sha256sum -c bimcde-<version>.tar.gz.sha256
```

The output must be `bimcde-<version>.tar.gz: OK`. If it is not, download again and do not install.

## 3. Install on the server

The examples assume Nextcloud in `/var/www/nextcloud` and the web server running as `www-data`. Adjust the paths and the user to your environment.

1. Find the folder for third-party apps. It is usually `custom_apps` (the `apps_paths` key of `config.php` needs a writable folder):

```bash
sudo -u www-data php /var/www/nextcloud/occ config:system:get apps_paths
```

2. Extract the package into that folder. The archive already contains the `bimcde/` folder:

```bash
sudo tar -xzf bimcde-<version>.tar.gz -C /var/www/nextcloud/custom_apps/
sudo chown -R www-data:www-data /var/www/nextcloud/custom_apps/bimcde
```

3. Enable the app:

```bash
sudo -u www-data php /var/www/nextcloud/occ app:enable bimcde
```

In the web interface, the app also shows up under **Apps › Your apps** once the package is extracted.

## 4. Initial setup (once)

You do not need to create accounts or edit the configuration by hand. When you **enable the app**, BIM CDE creates the **service account** (`cde`) with a random password that is discarded, blocks its login and protects it against deletion. The rest is done in **Administration › CDE BIM**:

> **What happens if you skip this?** The app already works once enabled: the service account exists and Nextcloud administrators can create projects. But only administrators can create projects until you pick groups, and the trash bin and versions keep Nextcloud's default retention, which may delete project files when space runs short. That is why BIM CDE warns the administrator: a yellow notice on the **BIM CDE** page and the warnings in **Administration › Overview**, both pointing to this screen, until everything is in order.

1. Open **Administration › CDE BIM** (as a Nextcloud administrator). The page shows three items and the state of each:
   - **Service account:** it should show as protected. If it does not exist yet (for example, automatic creation was turned off), use **Create and protect the service account**. If the account already existed, the app **does not change it** (it may belong to a person). On the first activation, when the administrator has not chosen a uid, it creates and starts using another account (`cde-bim`, or `cde-bim-2`… if taken) and the screen says so, with the option **Use "cde" instead** if the existing account really is the service account (for example, prepared earlier with files). Otherwise, confirm that it is the service account and use **Protect the account**, or **Create another service account** if it belongs to a person. The switch is only possible while no project has been created.
   - **Who can create projects:** Nextcloud administrators always can; pick groups (for example, `cde-managers`) to allow more people and use **Save**.
   - When you use any button that **changes** the configuration, Nextcloud asks for the **administrator's password** (password confirmation), as in other sensitive screens.
   - **Trash bin and versions retention:** use **Set the recommended retention (90, 365)** so Nextcloud does not delete items of any age. The button is disabled if `config.php` is read-only; then set the values in the file.
2. Open **Administration › Overview** and check the BIM CDE warnings (service account, retention, backup). The backup remains a **manual** step: see [service account](conta-dona.md), section 7.4.
3. Sign in as an administrator or as a user of the chosen groups, open **BIM CDE** in the app menu and create the first project.

### From the terminal

The same path exists as one command, useful for automated installs. It can be repeated safely:

```bash
sudo -u www-data php /var/www/nextcloud/occ bimcde:setup --creators=cde-managers --retention
```

With no options the command only shows the status and creates the service account if it does not exist. `--creators` sets the groups, `--retention` fixes an unsafe retention and `--adopt-account` protects a service account that already exists (removes its password and blocks its login); `--alternative-account` and `--use-existing-account` do the switch described above. See [`occ.md`](occ.md).

### Turn off automatic creation

If the service account must be created some other way (for example, by your own user backend), turn it off before enabling the app:

```bash
sudo -u www-data php /var/www/nextcloud/occ config:app:set bimcde auto_provision --value=0
```

### Manual alternative

The old steps still work: `occ user:add --display-name "CDE service account" cde`, then `occ bimcde:service-account:harden`, `occ config:app:set bimcde project_creators --type=array --value='["cde-managers"]'` and `occ config:system:set trashbin_retention_obligation --value="90, 365"` (the same for `versions_retention_obligation`).

## 5. Upgrade

1. Back up (database, data directory and `config.php` together).
2. Download and verify the package of the new version (section 2).
3. Replace the app folder and let Nextcloud run the migrations:

```bash
sudo -u www-data php /var/www/nextcloud/occ maintenance:mode --on
sudo rm -rf /var/www/nextcloud/custom_apps/bimcde
sudo tar -xzf bimcde-<version>.tar.gz -C /var/www/nextcloud/custom_apps/
sudo chown -R www-data:www-data /var/www/nextcloud/custom_apps/bimcde
sudo -u www-data php /var/www/nextcloud/occ upgrade
sudo -u www-data php /var/www/nextcloud/occ maintenance:mode --off
```

4. If the server keeps a route cache in memory (APCu), restart the web server (for example `sudo systemctl restart apache2`) so the new routes take effect.

When **upgrading Nextcloud** to a new major version, upgrade the app **first**: without a compatible version Nextcloud disables the app, and projects in legacy mode lose the permission mask (see ADR-001).

## 6. Uninstall

`occ app:disable bimcde` disables the app without deleting anything: the files stay in the service account as ordinary Nextcloud folders and shares. **Never delete or disable the service account.**

Removing the app (`occ app:remove bimcde`) **does not delete data either**, on purpose: projects, revisions and the audit trail are the company's compliance record. What stays on the server:

- the `oc_bimcde_*` database tables (24 tables: projects, teams, participations, containers, revisions, issues, audit, among others);
- the project folders and shares in the service account (default `cde`), and the `bimcde-*` groups the app created;
- the container-state system tags (one per state) and the app's configuration keys (`oc_appconfig`, `appid = 'bimcde'`).

Without the app, the native shares keep their permissions (the permission mask of legacy-mode projects does not, see ADR-001). To delete everything, take a database and file backup **first** and ask whoever administers the database to remove these items; Nextcloud does not drop an app's tables by itself.

## 7. Common problems

| Symptom | Likely cause |
|---|---|
| `app:enable` says the app is not compatible | Nextcloud is not version 35, or PHP is outside 8.3–8.5 |
| The app does not show up | The folder is not named `bimcde` (the folder name must equal the app ID), or the files are not owned by the web server user |
| Blank page or 404 after an upgrade | Route cache: restart the web server |
| Project trash restore never happens, or due-date reminders never arrive | The system cron is not running |
