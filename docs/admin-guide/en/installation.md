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

1. **Create the service account** that will hold the project files (default `cde`). Pick a long password; it is replaced in the next step:

```bash
sudo -u www-data php /var/www/nextcloud/occ user:add --display-name "CDE service account" cde
```

2. **Harden the account** (random password discarded, login blocked, protection against deletion):

```bash
sudo -u www-data php /var/www/nextcloud/occ bimcde:service-account:harden
```

3. **Define who may create projects** (manager groups; see [Configuration](configuration.md)):

```bash
sudo -u www-data php /var/www/nextcloud/occ config:app:set bimcde project_creators --type=array --value='["cde-managers"]'
```

4. **Set the retention** of the trash and the versions, so Nextcloud does not delete items of any age:

```bash
sudo -u www-data php /var/www/nextcloud/occ config:system:set trashbin_retention_obligation --value="90, 365"
sudo -u www-data php /var/www/nextcloud/occ config:system:set versions_retention_obligation --value="90, 365"
```

5. Open **Administration › Overview** and check the BIM CDE warnings (service account, retention, backup).
6. Sign in as a user of the manager group, open **BIM CDE** in the app menu and create the first project.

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

## 7. Common problems

| Symptom | Likely cause |
|---|---|
| `app:enable` says the app is not compatible | Nextcloud is not version 35, or PHP is outside 8.3–8.5 |
| The app does not show up | The folder is not named `bimcde` (the folder name must equal the app ID), or the files are not owned by the web server user |
| Blank page or 404 after an upgrade | Route cache: restart the web server |
| Project trash restore never happens, or due-date reminders never arrive | The system cron is not running |
