# Zabbix-Update-All-Templates


[![](https://img.shields.io/badge/View-My_Profile-green?logo=GitHub)](https://github.com/Udeus)
[![](https://img.shields.io/badge/View-My_Repositories-blue?logo=GitHub)](https://github.com/Udeus?tab=repositories)
![](https://img.shields.io/github/license/udeus/Zabbix-Update-All-Templates)

Script for updating official Zabbix templates using Zabbix API.

Script checks the version of your Zabbix server, downloads official templates for this version from [git.zabbix.com](https://git.zabbix.com/projects/ZBX/repos/zabbix/browse/templates) (or from [GitHub mirror](https://github.com/zabbix/zabbix) if git.zabbix.com is unreachable) and imports them into Zabbix. You can update one template or all templates at once. Before update you can create backup of templates and restore it later.


## Requirements
- Python 3.10 or newer + pip
- Zabbix server 6.x, 7.x or 8.0
- Zabbix API token (user with Super admin role is recommended, script creates missing template groups and host groups, e.g. `Applications`, during import)
- Access to `git.zabbix.com` or `github.com` from the computer where you run the script (GitHub mirror has only supported versions: 6.0, 7.0, 7.4, 8.0)


## Installation
Download scripts:
```
git clone https://github.com/Udeus/Zabbix-Update-All-Templates.git && cd Zabbix-Update-All-Templates
```

Install the required libraries:
```
pip install -r requirements.txt
```

Debian based systems may show an error message "error: externally-managed-environment".
<br>
In this case use virtual environment:
```
python3 -m venv .venv
.venv/bin/pip install -r requirements.txt
.venv/bin/python main.py
```

or install dependencies manually:
```
apt install python3-requests python3-tabulate python3-dotenv
```


## API token
Create API token in Zabbix frontend:
- Zabbix 6.4 / 7.x / 8.0: **Users → API tokens → Create API token**
- Zabbix 6.0 / 6.2: **Administration → General → API tokens → Create API token**

Copy the token after creation, Zabbix shows it only once.


## Configuration
Zabbix url and API token can be set in 3 ways:

**1. `.env` file (recommended)**

Copy `.env.example` to `.env` and fill in values:
```
ZABBIX_URL=https://zabbix.example.com
ZABBIX_API_TOKEN=your_api_token
```

**2. Arguments**
```
python main.py --url https://zabbix.example.com --token <zabbix_api_token>
```

**3. Type in terminal**

Run `python main.py` without arguments and script will ask for url and token. Token is not visible when you type it.

<br>

Arguments have priority over `.env` file and environment variables, so you can keep default server in `.env` and use `--url` and `--token` for another one.

Url can be with or without `/api_jsonrpc.php` at the end. You can also paste url from browser, for example `http://192.168.1.10/zabbix/zabbix.php?action=dashboard.view`. If you don't add `http://` or `https://`, script uses `https://`.

If script shows `Zabbix API not found`, check that url is the same as in browser. Zabbix installed from packages is usually available at `http://<server_ip>/zabbix`, not `http://<server_ip>`.


## Usage

### Interactive mode
```
python main.py
```
After start script shows list of commands. Type command and press Enter.

Templates for your Zabbix version are downloaded at first `template update` or `template update all` and used until you close the script.

| Command                  | Description                                                                   |
|--------------------------|-------------------------------------------------------------------------------|
| help                     | Show all commands                                                             |
| template list            | Show all templates in Zabbix with ID                                          |
| template update          | Update one template, script asks for template name                            |
| template update all      | Update all templates (creates backup before update)                           |
| template update existing | Update only templates that are in Zabbix (creates backup before update)       |
| template add missing     | Add only templates that are not in Zabbix, existing templates are not changed |
| backup create            | Create backup of one template, script asks for template ID                    |
| backup create all        | Create backup of all templates                                                |
| backup list              | Show list of all backups                                                      |
| backup restore           | Restore selected backup, script asks for backup ID                            |
| backup delete            | Delete selected backup, script asks for backup ID                             |
| about                    | About script                                                                  |
| exit                     | Close script                                                                  |

`template update` needs full template name, for example `Linux by Zabbix agent`. Template names can be checked with `template list`.

### Automatic mode
Update all templates without any questions and close script (url and token must be set in `.env` or arguments):
```
python main.py --update
```

Update only templates that are in Zabbix or add only new templates:
```
python main.py --update --only-existing
python main.py --update --only-missing
```

Example cron job (every Sunday at 3:00):
```
0 3 * * 0 cd /opt/Zabbix-Update-All-Templates && /usr/bin/python3 main.py --update
```

### Options

| Option            | Description                                                                                               |
|-------------------|-----------------------------------------------------------------------------------------------------------|
| `--url`           | Zabbix url address                                                                                        |
| `--token`         | Zabbix API token                                                                                          |
| `--update`        | Update all templates and close script                                                                     |
| `--no-backup`     | Don't create backup before update all templates                                                           |
| `--only-existing` | With `--update`, update only templates that are in Zabbix                                                 |
| `--only-missing`  | With `--update`, add only templates that are not in Zabbix                                                |
| `--no-verify`     | Turn off SSL certificate verification for Zabbix server (download of templates is always verified)        |
| `-h`, `--help`    | Show help                                                                                                 |


## Warning
Update removes items, triggers, discovery rules, graphs, web scenarios and dashboards that are not in the official template. If you added your own elements to the official templates, they will be deleted. Better way is to create your own template and link it to the official one.

`template update all` imports all official templates for your Zabbix version, also templates that you don't have in Zabbix yet. If you want to update only templates that you already have, use `template update existing`. To add only new templates, use `template add missing`.

Before `template update all` (and `--update`) script creates backup of all templates. To skip backup use `--no-backup`.


## Backups
Backups are saved in `backups/` directory, every backup in separate folder `<ID>-<date>-<time>`, for example `3-17.03.2026-20.30`. Every template is saved as separate `.yaml` file, so you can also import it manually in Zabbix frontend.

`backup restore` imports all templates from selected backup back to Zabbix.


## Files
| File / directory | Description                                |
|------------------|--------------------------------------------|
| `actions.log`    | Log of actions and errors                  |
| `backups/`       | Backups of templates                       |
| `templates/`     | Downloaded templates, removed after `exit` |

All files are created in directory where you run the script.


## PHP version
`main.php` is PHP version of this script (community contribution). It requires `php-curl` and `php-zip` extensions. Python version is the main one.


### License

License: https://github.com/Udeus/Zabbix-Update-All-Templates?tab=GPL-3.0-1-ov-file
