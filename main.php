<?php

/**
 * PHP version of python script main.py created by Andrzej Pietryga
 * https://github.com/Udeus/Zabbix-Update-All-Templates
 *
 * Tested on Debian 12 with Debian supplied php-8.2 packages and Zabbix 7.4.x
 *
 * Requires these php packages/extensions:
 * - php8.2-curl
 * - php8.2-zip
 *
 * Uses the same methods as the pythong script to set the zabbix api url & key
 * - ENV File
 * - ENV Variables
 * - COMMAND LINE
 *
 */


// --- LOAD .env FILE if exists
$envFilepath = '.env';
if (file_exists($envFilepath)) {
	$env = file_get_contents($envFilepath);
	$lines = explode("\n",$env);

	foreach ($lines as $line) {
		preg_match("/([^#]+)=(.*)/",$line,$matches);
		if (isset($matches[2])) {
			putenv(trim($line));
		}
	}
}

// --- CONFIGURATION ---
// Replace with your Zabbix URL and API Token or set them as environment variables.
$api_url = getenv('ZABBIX_URL') ?: '';
$api_token = getenv('ZABBIX_API_TOKEN') ?: '';

$commandsList = [
	"help" => "Show all commands",
	"template list" => "Show all templates and ID",
	"template update" => "Update one template",
	"template update all" => "Update all templates",
	"template update existing" => "Update only templates that are in Zabbix",
	"template add missing" => "Add only templates that are not in Zabbix",
	"backup create" => "Create backup of one template",
	"backup create all" => "Create backup of all templates",
	"backup list" => "Show list of all backups",
	"backup restore" => "Restore selected backup",
	"backup delete" => "Delete selected backup",
	"about" => "About script",
	"exit" => "Close script"
];

$scriptInfo = [
	["Version", "2.0.1"],
	["Author", "Andrzej Pietryga"],
	["Contact", "https://github.com/Udeus"],
	["License", "GPL-3.0"],
	["Repository", "https://github.com/Udeus/Zabbix-Update-All-Templates"]
];

// --- ARGUMENT PARSING ---
$options = getopt("u:t:", ["url:", "token:", "update", "no-verify", "no-backup", "only-existing", "only-missing"]);

$verifySsl = !isset($options['no-verify']);
$updateAll = isset($options['update']);
$noBackup = isset($options['no-backup']);
$onlyExisting = isset($options['only-existing']);
$onlyMissing = isset($options['only-missing']);

if ($onlyExisting && $onlyMissing) {
	echo "Use only one of --only-existing and --only-missing\n";
	exit(1);
}

if (($onlyExisting || $onlyMissing) && !$updateAll) {
	echo "--only-existing and --only-missing work only with --update\n";
	exit(1);
}
$zabbixVersion = null;
$terminalWidth = exec('tput cols') ?: 80;


// --- UTILITY FUNCTIONS (from utils.py) ---
/**
 * Retrieves a configuration value from an argument, an environment variable, or user input.
 *
 * @param string      $envVar       The name of the environment variable.
 * @param string|null $argValue     An optional value passed as an argument.
 * @param string|null $inputPrompt  An optional prompt for user input.
 * @param bool        $secret       Hide user input (Linux only).
 *
 * @return string The configuration value.
 *
 * @throws ValueError If the configuration value is not found.
 */
function getConfigValue(string $envVar, ?string $argValue = null, ?string $inputPrompt = null, bool $secret = false): string
{
	if ($argValue) {
		return trim($argValue);
	}

	$value = getenv($envVar);

	if ($value) {
		return trim($value);
	}

	if ($inputPrompt) {
		$hideInput = $secret && DIRECTORY_SEPARATOR === '/' && stream_isatty(STDIN);

		echo $inputPrompt;

		if ($hideInput) {
			shell_exec('stty -echo');
		}

		$handle = fopen("php://stdin", 'rb');
		$input = trim(fgets($handle));
		fclose($handle);

		if ($hideInput) {
			shell_exec('stty echo');
			echo "\n";
		}

		return $input;
	}

	throw new ValueError("Configuration value for '{$envVar}' is missing.");
}


/**
 * Gets the next available backup ID.
 *
 * @return int The next backup ID.
 */
function getNextBackupId(): int
{
	if (!is_dir('backups')) {
		return 1;
	}

	$existingBackups = [];
	$dirnames = scandir('backups');

	foreach ($dirnames as $dirname) {
		if ($dirname === '.' || $dirname === '..') {
			continue;
		}

		if (str_contains($dirname, '-') !== false) {
			$parts = explode('-', $dirname);
			try {
				$backupId = (int)$parts[0];
				$existingBackups[] = $backupId;
			} catch (Exception $e) {
				continue;
			}
		}
	}

	return empty($existingBackups) ? 1 : max($existingBackups) + 1;
}

/**
 * Formats a URL to point to the Zabbix API endpoint.
 *
 * @param string $url The base URL.
 *
 * @return string The formatted Zabbix API URL.
 */
function zabbixUrl(string $url): string
{
	$url = explode('?', $url)[0];

	if (str_ends_with($url, '.php') && !str_ends_with($url, '/api_jsonrpc.php')) {
		$url = substr($url, 0, strrpos($url, '/'));
	}

	if (!str_ends_with($url, '/api_jsonrpc.php')) {
		if (!str_ends_with($url, '/')) {
			$url .= '/';
		}
		$url .= 'api_jsonrpc.php';
	}

	if (!preg_match('#^https?://#', $url)) {
		$url = "https://{$url}";
	}

	return $url;
}


/**
 * Reads a YAML file.
 *
 * @param string $filename The path to the YAML file.
 *
 * @return string Content of the file.
 */
function getFile(string $filename): string
{
	if (!file_exists($filename)) {
		throw new RuntimeException("File not found: {$filename}");
	}

	return file_get_contents($filename);
}

// --- CORE LOGIC ---
$api_url = zabbixUrl(getConfigValue('ZABBIX_URL', $options['url'] ?? null, "Zabbix URL address: "));
$api_token = getConfigValue('ZABBIX_API_TOKEN', $options['token'] ?? null, "Zabbix API token: ", true);

// Basic logging function
function logAction($message, $level = 'INFO'): void
{
	$timestamp = date("Y-m-d H:i");
	$logFile = fopen("actions.log", 'ab');
	fwrite($logFile, "[{$timestamp}][{$level}] {$message}\n");
	fclose($logFile);
}

function connectApi(string $method, array $params = [], ?array $header = null)
{
	global $api_url, $api_token, $verifySsl, $zabbixVersion;

	$data = [
		'jsonrpc' => '2.0',
		'method' => $method,
		'params' => $params ?: new stdClass(),
		'id' => 1
	];

	if (in_array($zabbixVersion, ['6.0', '6.2'], true)) {
		$header = ['Content-Type: application/json-rpc'];
		$data['auth'] = $api_token;
	} elseif (!$header) {
		$header = ['Authorization: Bearer ' . $api_token, 'Content-Type: application/json-rpc'];
	}

	$ch = curl_init();
	curl_setopt($ch, CURLOPT_URL, $api_url);
	curl_setopt($ch, CURLOPT_POST, true);
	curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_THROW_ON_ERROR));
	curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

	if (!$verifySsl) {
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
	}

	$response = curl_exec($ch);

	if (curl_errno($ch)) {
		$error = curl_error($ch);
		curl_close($ch);
		logAction("cURL error: " . $error, 'ERROR');
		throw new RuntimeException("Error API: " . $error);
	}

	$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);

	$responseData = json_decode($response, true);

	if (!is_array($responseData)) {
		logAction("Non-JSON response from API (status=" . $httpCode . "): " . substr($response, 0, 200), 'ERROR');
		throw new RuntimeException("Zabbix API not found at " . $api_url . " (HTTP " . $httpCode . "), check Zabbix url, e.g. http://192.168.1.10/zabbix");
	}

	if (isset($responseData['error'])) {
		$error = $responseData['error'];
		logAction("API error: " . json_encode($error, JSON_THROW_ON_ERROR), 'ERROR');
		throw new RuntimeException("API error: " . $error['message'] . " " . ($error['data'] ?? ''));
	}

	if (!array_key_exists('result', $responseData)) {
		logAction("Unexpected API response: " . $response, 'ERROR');
		throw new RuntimeException("Missing result in API response");
	}

	return $responseData['result'];
}

try {
	$header = ['Content-Type: application/json-rpc'];

	$apiVersion = connectApi('apiinfo.version', [], $header);
	preg_match("/^(\d+\.\d+)/", $apiVersion, $matches);
	$zabbixVersion = $matches[1] ?? null;

	if (!$zabbixVersion) {
		throw new RuntimeException("Unknown Zabbix version: {$apiVersion}");
	}

	if (version_compare($zabbixVersion, '6.0', '<')) {
		logAction("Zabbix {$apiVersion} is not supported", 'ERROR');
		echo "Zabbix {$apiVersion} is not supported, script works with Zabbix 6.0 or newer\n";
		exit(1);
	}
} catch (Exception $e) {
	logAction("Initialization error: " . $e->getMessage(), 'ERROR');
	echo "Error: " . $e->getMessage() . "\n";
	exit(1);
}

// Check API Token
try {
	$header = ['Authorization: Bearer ' . $api_token, 'Content-Type: application/json-rpc'];
	connectApi('token.get', ['output' => 'extend'], $header);
} catch (Exception $e) {
	logAction("Error API: Correct your token", 'ERROR');
	echo "Error API: Correct your token\n";
	exit(1);
}

// --- COMMAND FUNCTIONS ---

function getTemplates(): void
{
	$response = connectApi('template.get', ['output' => ['name', 'groupid']]);
	// Simple table-like printout for demonstration
	echo "templateid\tname\t\tgroupid\n";
	echo "------------------------------------------------------\n";
	foreach ($response as $item) {
		echo sprintf("%s\t\t%s\n", $item['templateid'], $item['name']);
	}
}

function createOneBackup(): void
{
	echo "Template ID: ";
	$template_id = trim(fgets(STDIN));

	$response = connectApi('template.get', ['output' => ['name'], 'templateids' => $template_id]);

	if (empty($response)) {
		echo "Template with ID {$template_id} not found. Use 'template list' to see available templates.\n";
		return;
	}

	$template_name = $response[0]['name'];

	$response = connectApi('configuration.export', ['options' => ['templates' => [$template_id]], 'format' => 'yaml']);

	$backup_id = getNextBackupId();
	$date_create = date("d.m.Y");
	$time_create = date("H.i");
	$backup_path = "backups/{$backup_id}-{$date_create}-{$time_create}";

	if (!is_dir($backup_path)) {
		if (!mkdir($backup_path, 0750, true) && !is_dir($backup_path)) {
			throw new RuntimeException(sprintf('Directory "%s" was not created', $backup_path));
		}
	}

	file_put_contents("{$backup_path}/{$template_name}.yaml", $response);

	logAction("Backup {$template_name} template created");
	echo "Backup template {$template_name} created\n";
}

function createBackups(): void
{
	$resp_template_list = connectApi('template.get', ['output' => ['name', 'groupid']]);

	$template_number = 1;
	$list_length = count($resp_template_list);

	$backup_id = getNextBackupId();
	$date_create = date("d.m.Y");
	$time_create = date("H.i");
	$backup_path = "backups/{$backup_id}-{$date_create}-{$time_create}";

	if (!is_dir($backup_path)) {
		if (!mkdir($backup_path, 0750, true) && !is_dir($backup_path)) {
			throw new RuntimeException(sprintf('Directory "%s" was not created', $backup_path));
		}
	}

	foreach ($resp_template_list as $item) {
		$template_id = $item['templateid'];
		$template_name = $item['name'];

		$response = connectApi('configuration.export', ['options' => ['templates' => [$template_id]], 'format' => 'yaml']);

		echo "{$template_number}/{$list_length}\n";
		$template_number++;

		file_put_contents("{$backup_path}/{$template_name}.yaml", $response);
	}

	logAction("All backups created");
	echo "All backups created\n";
}

function listBackups(): void
{
	$backups_list = [];
	$backups_dir = 'backups';

	if (!is_dir($backups_dir)) {
		echo "No backups found\n";
		return;
	}

	$dirs = scandir($backups_dir);
	sort($dirs);

	foreach ($dirs as $dir) {
		if ($dir === '.' || $dir === '..') {
			continue;
		}

		$backup_path = "{$backups_dir}/{$dir}";

		if (is_dir($backup_path)) {
			try {
				$parts = explode('-', $dir);
				if (count($parts) === 3) {
					$backup_id = $parts[0];
					$date = $parts[1];
					$time = $parts[2];
					$templates_count = count(glob("{$backup_path}/*.yaml"));
					$backups_list[] = [$backup_id, $date, $time, $templates_count];
				}
			} catch (Exception $e) {
				continue;
			}
		}
	}

	if (empty($backups_list)) {
		echo "No backups found\n";
	} else {
		// Simple table-like printout
		echo "ID\tDate\t\tTime\tTemplates count\n";
		echo "----------------------------------------------\n";
		foreach ($backups_list as $backup) {
			echo implode("\t", $backup) . "\n";
		}
	}
}

function deleteBackup(): void
{
	listBackups();

	$backups_dir = 'backups';

	if (!is_dir($backups_dir)) {
		return;
	}

	echo "Enter backup ID to delete: ";
	$backup_id = trim(fgets(STDIN));

	$backup_to_delete = null;

	foreach (scandir($backups_dir) as $dir) {
		if (str_starts_with($dir, "{$backup_id}-")) {
			$backup_to_delete = $dir;
			break;
		}
	}

	if ($backup_to_delete === null) {
		echo "Backup with ID {$backup_id} not found. Use 'backup list' to see available backups.\n";
		return;
	}

	echo "Are you sure you want to delete backup {$backup_to_delete}? (yes/no): ";
	$confirmation = trim(fgets(STDIN));

	if (strtolower($confirmation) === 'yes') {
		try {
			$backup_path = "{$backups_dir}/{$backup_to_delete}";
			if (is_dir($backup_path)) {
				$files = glob("{$backup_path}/*");
				foreach ($files as $file) {
					if (is_file($file)) {
						unlink($file);
					}
				}
				rmdir($backup_path);
			}

			echo "Backup {$backup_to_delete} has been deleted\n";
			logAction("Deleted backup {$backup_to_delete}");
		} catch (Exception $e) {
			echo "Error occurred while deleting backup: " . $e->getMessage() . "\n";
			logAction("Error deleting backup {$backup_to_delete}: " . $e->getMessage(), 'ERROR');
		}
	} else {
		echo "Backup deletion cancelled\n";
	}
}

function restoreBackup(): void
{
	listBackups();

	$backups_dir = 'backups';

	if (!is_dir($backups_dir)) {
		return;
	}

	echo "Enter backup ID to restore: ";
	$backup_id = trim(fgets(STDIN));

	$backup_to_restore = null;

	foreach (scandir($backups_dir) as $dir) {
		if (str_starts_with($dir, "{$backup_id}-")) {
			$backup_to_restore = $dir;
			break;
		}
	}

	if ($backup_to_restore === null) {
		echo "Backup with ID {$backup_id} not found. Use 'backup list' to see available backups.\n";
		return;
	}

	$backup_path = "{$backups_dir}/{$backup_to_restore}";
	if (!is_dir($backup_path)) {
		echo "Backup directory does not exist: {$backup_path}\n";
		return;
	}

	echo "Are you sure you want to restore backup {$backup_to_restore}? (yes/no): ";
	$confirmation = trim(fgets(STDIN));

	if (strtolower($confirmation) === 'yes') {
		try {
			$files = glob("{$backup_path}/*.yaml");
			foreach ($files as $file) {
				updateTemplate($file);
				echo "Restored template: " . basename($file) . "\n";
			}

			echo "Successfully restored backup {$backup_to_restore}\n";
			logAction("Restored backup {$backup_to_restore}");
		} catch (Exception $e) {
			echo "Error occurred while restoring backup: " . $e->getMessage() . "\n";
			logAction("Error restoring backup {$backup_to_restore}: " . $e->getMessage(), 'ERROR');
		}
	} else {
		echo "Backup restoration cancelled\n";
	}
}

function updateTemplate($filename): void
{
	global $zabbixVersion;

	echo "Update: {$filename}\n";
	$data_file = getFile($filename);

	$rules = [
		'templates' => ['createMissing' => true, 'updateExisting' => true],
		'templateDashboards' => ['createMissing' => true, 'updateExisting' => true, 'deleteMissing' => true],
		'templateLinkage' => ['createMissing' => true],
		'items' => ['createMissing' => true, 'updateExisting' => true, 'deleteMissing' => true],
		'discoveryRules' => ['createMissing' => true, 'updateExisting' => true, 'deleteMissing' => true],
		'triggers' => ['createMissing' => true, 'updateExisting' => true, 'deleteMissing' => true],
		'graphs' => ['createMissing' => true, 'updateExisting' => true, 'deleteMissing' => true],
		'httptests' => ['createMissing' => true, 'updateExisting' => true, 'deleteMissing' => true],
		'valueMaps' => ['createMissing' => true, 'updateExisting' => true]
	];

	if ($zabbixVersion === '6.0') {
		$rules['groups'] = ['createMissing' => true];
	} else {
		$rules['template_groups'] = ['createMissing' => true, 'updateExisting' => true];
		$rules['host_groups'] = ['createMissing' => true];
	}

	connectApi('configuration.import', ['format' => 'yaml', 'rules' => $rules, 'source' => $data_file]);
}

function templateSources(): array
{
	global $zabbixVersion;

	return [
		'git.zabbix.com' => "https://git.zabbix.com/rest/api/latest/projects/ZBX/repos/zabbix/archive?at=refs%2Fheads%2Frelease%2F{$zabbixVersion}&format=zip&path=templates",
		'github.com' => "https://codeload.github.com/zabbix/zabbix/zip/refs/heads/release/{$zabbixVersion}",
	];
}

function downloadFile(string $url, string $sourceName, string $filename): void
{
	for ($attempt = 1; $attempt <= 3; $attempt++) {
		if (@copy($url, $filename)) {
			return;
		}

		$error = error_get_last()['message'] ?? 'Failed to download templates.';

		if ($attempt === 3 || !str_contains($error, '429')) {
			throw new RuntimeException($error);
		}

		echo "Too many requests to {$sourceName}, next try in 30 seconds
";
		sleep(30);
	}
}

function extractTemplates(string $filename): void
{
	// git.zabbix.com archive has templates/ in root, GitHub archive has <repo>-<branch>/templates/
	$zip = new ZipArchive;
	if ($zip->open($filename) !== TRUE) {
		throw new RuntimeException('Failed to open zip file.');
	}

	$members = [];
	for ($i = 0; $i < $zip->numFiles; $i++) {
		$name = $zip->getNameIndex($i);
		if (in_array('templates', array_slice(explode('/', $name), 0, 2), true)) {
			$members[] = $name;
		}
	}

	if (!$members) {
		$zip->close();
		throw new RuntimeException('No templates in downloaded archive.');
	}

	$zip->extractTo('tmp/', $members);
	$zip->close();

	$parts = explode('/', $members[0]);
	$templatesDir = 'tmp/' . implode('/', array_slice($parts, 0, array_search('templates', $parts, true) + 1));
	rename($templatesDir, 'templates');
}

function downloadTemplates(): void
{
	global $zabbixVersion;

	echo "Downloading all templates for Zabbix {$zabbixVersion}
";

	$nameZipFile = "zabbix.zip";
	exec("rm -rf templates");

	foreach (templateSources() as $sourceName => $url) {
		try {
			echo "Downloading from {$sourceName}...
";
			downloadFile($url, $sourceName, $nameZipFile);
			extractTemplates($nameZipFile);
			logAction("Templates downloaded from {$sourceName}");
			echo "Templates downloaded successfully
";
			return;
		} catch (Exception $e) {
			logAction("Error downloading templates from {$sourceName}: " . $e->getMessage(), 'ERROR');
			echo "Download from {$sourceName} failed: " . $e->getMessage() . "
";
			exec("rm -rf templates");
		} finally {
			exec("rm -rf tmp");
			if (file_exists($nameZipFile)) {
				unlink($nameZipFile);
			}
		}
	}
}

function checkTemplates(): bool
{
	if (!is_dir('templates')) {
		downloadTemplates();
	}

	if (!is_dir('templates')) {
		logAction("Templates are not downloaded", 'ERROR');
		echo "Templates are not downloaded, try again later\n";
		return false;
	}

	return true;
}

function getTemplateNames(string $filename): array
{
	preg_match_all("/^      template: (.+?)\r?$/m", getFile($filename), $matches);
	return array_map(static fn($name) => trim($name, "'"), $matches[1]);
}

function updateAllTemplate(?string $mode = null): void
{
	global $noBackup;

	if (!checkTemplates()) {
		return;
	}

	if ($mode !== 'missing' && !$noBackup) {
		echo "Creating backup of all templates before update\n";
		createBackups();
	}

	$zabbixTemplates = array_column(connectApi('template.get', ['output' => ['host']]), 'host');

	$dir = new RecursiveDirectoryIterator('templates');
	$it = new RecursiveIteratorIterator($dir);
	$updated = 0;
	$skipped = 0;
	$errors = 0;

	foreach ($it as $file) {
		if ($file->isDir() || !str_ends_with($file->getFilename(), '.yaml')) {
			continue;
		}

		try {
			$templateNames = getTemplateNames($file->getPathname());
			if (!$templateNames) {
				continue;
			}

			if ($mode) {
				$templateExists = (bool)array_intersect($templateNames, $zabbixTemplates);
				if (($mode === 'missing' && $templateExists) || ($mode === 'existing' && !$templateExists)) {
					$skipped++;
					continue;
				}
			}

			updateTemplate($file->getPathname());
			$updated++;
		} catch (Exception $e) {
			$errors++;
			logAction("Error updating {$file->getPathname()}: " . $e->getMessage(), 'ERROR');
			echo "Error updating {$file->getPathname()}: " . $e->getMessage() . "\n";
		}
	}

	logAction("Updated templates: {$updated}, skipped: {$skipped}, errors: {$errors}");
	echo "Templates updated: {$updated}, skipped: {$skipped}, errors: {$errors}\n";
}

function updateExistingTemplates(): void
{
	updateAllTemplate('existing');
}

function addMissingTemplates(): void
{
	updateAllTemplate('missing');
}

function updateOneTemplate(): void
{
	if (!checkTemplates()) {
		return;
	}

	echo "Template Name: ";
	$template_name = trim(fgets(STDIN));
	$found = false;

	$dir = new RecursiveDirectoryIterator('templates');
	$it = new RecursiveIteratorIterator($dir);

	foreach ($it as $file) {
		if ($file->isDir() || !str_ends_with($file->getFilename(), '.yaml')) {
			continue;
		}

		$filePath = $file->getPathname();

		try {
			$content = file_get_contents($filePath);
			preg_match_all("/^      template: (.+?)\r?\n      name: (.+?)\r?$/m", $content, $matches, PREG_SET_ORDER);

			foreach ($matches as $match) {
				if (in_array($template_name, [trim($match[1], "'"), trim($match[2], "'")], true)) {
					$found = true;
					updateTemplate($filePath);
					logAction("Updated template {$template_name}");
					echo "Updated template {$template_name}\n";
					break;
				}
			}
		} catch (Exception $e) {
			logAction("Error file {$filePath}: " . $e->getMessage(), 'ERROR');
			echo "Error file {$filePath}: " . $e->getMessage() . "\n";
		}
	}

	if (!$found) {
		echo "Template {$template_name} not found in downloaded templates\n";
	}
}

function helpCommand(): void
{
	global $commandsList;
	echo "Command\t\tDescription\n";
	echo "------------------------------------------------------\n";
	foreach ($commandsList as $command => $description) {
		echo sprintf("%s\t\t%s\n", $command, $description);
	}
	echo "How to use: https://github.com/Udeus/Zabbix-Update-All-Templates\n";
}

function printAbout(): void
{
	global $scriptInfo;
	echo "-----------------------------------\n";
	foreach ($scriptInfo as $info) {
		echo sprintf("%s\t\t%s\n", $info[0], $info[1]);
	}
	echo "-----------------------------------\n";
}

function exitScript(): void
{
	echo "Closing the script...\n";
	if (is_dir('templates')) {
		exec("rm -rf templates");
	}
	exit();
}

$commands = [
	'help' => 'helpCommand',
	'template list' => 'getTemplates',
	'template update' => 'updateOneTemplate',
	'template update all' => 'updateAllTemplate',
	'template update existing' => 'updateExistingTemplates',
	'template add missing' => 'addMissingTemplates',
	'backup create' => 'createOneBackup',
	'backup create all' => 'createBackups',
	'backup list' => 'listBackups',
	'backup restore' => 'restoreBackup',
	'backup delete' => 'deleteBackup',
	'about' => 'printAbout',
	'exit' => 'exitScript'
];

function executeCommand(): void
{
	global $commands;
	echo "Command: ";
	$command = fgets(STDIN);

	if ($command === false) {
		echo "\n";
		exitScript();
	}

	$command = trim($command);
	$action = $commands[strtolower($command)] ?? null;

	if ($action) {
		try {
			call_user_func($action);
		} catch (Exception $e) {
			logAction("Error command '{$command}': " . $e->getMessage(), 'ERROR');
			echo "Error: " . $e->getMessage() . "\n";
		}
	} else {
		echo "Command not found. Type 'help' to see available commands.\n";
	}
}

// --- MAIN EXECUTION ---
if (!empty($api_url) && !empty($api_token)) {
	helpCommand();

	if ($updateAll) {
		if (!checkTemplates()) {
			exit(1);
		}
		if ($onlyExisting) {
			updateExistingTemplates();
		} elseif ($onlyMissing) {
			addMissingTemplates();
		} else {
			updateAllTemplate();
		}
		exit();
	}

	if (function_exists('pcntl_async_signals')) {
		pcntl_async_signals(true);
		pcntl_signal(SIGINT, static function () {
			echo "\n";
			exitScript();
		});
	}

	while (true) {
		executeCommand();
	}
}