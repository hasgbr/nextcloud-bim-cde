# Configuration

## Who can create projects

By default only Nextcloud administrators create projects from the web interface. To allow other
people, put them in a Nextcloud group and store the group id in the `project_creators` setting
(a JSON list of group ids):

```bash
occ config:app:set bimcde project_creators --type=array --value='["cde-managers"]'
```

To go back to the default:

```bash
occ config:app:delete bimcde project_creators
```

Whoever creates a project joins it as **CDE administrator** and can then add participants and
teams. The restriction does not apply on the command line (`occ bimcde:project:create`): anyone
with access to `occ` already administers the server.

> The change may take a few seconds to apply to every web server process (local cache of the
> configuration).
