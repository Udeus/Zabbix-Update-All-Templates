import os
from getpass import getpass
from dotenv import load_dotenv

load_dotenv()


def get_config_value(env_var, arg_value=None, input_prompt=None, secret=False):
    if arg_value:
        return arg_value.strip()

    value = os.getenv(env_var)

    if value:
        return value.strip()

    if input_prompt:
        if secret:
            return getpass(input_prompt).strip()
        return input(input_prompt).strip()

    raise ValueError(f"Configuration value for '{env_var}' is missing.")


def get_next_backup_id():
    if not os.path.exists("backups"):
        return 1

    existing_backups = []
    for dirname in os.listdir("backups"):
        if '-' in dirname:
            try:
                backup_id = int(dirname.split('-')[0])
                existing_backups.append(backup_id)
            except ValueError:
                continue

    return max(existing_backups, default=0) + 1


def zabbix_url(url):
    url = url.split('?')[0]
    if url.endswith('.php') and not url.endswith('/api_jsonrpc.php'):
        url = url.rsplit('/', 1)[0]
    if not url.endswith('/api_jsonrpc.php'):
        if not url.endswith('/'):
            url += '/'
        url += 'api_jsonrpc.php'
    if not url.startswith(('http://', 'https://')):
        url = f"https://{url}"
    return url


def get_file(filename):
    with open(filename, 'r', encoding='utf-8') as file:
        return file.read()
