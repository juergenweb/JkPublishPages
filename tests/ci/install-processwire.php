<?php

/**
 * JkPublishPages - CI: install ProcessWire with this module for the integration tests and the WireTest
 *
 * Installs a fresh ProcessWire (cloned from GitHub) without the web installer, copies this module into it and
 * installs it. Used by the GitHub Actions workflow, but can also be used locally.
 *
 * Usage (from any directory):
 *
 *   php tests/ci/install-processwire.php <processwire root> [admin language: default|de]
 *
 * Database settings via environment variables: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS
 * (defaults: 127.0.0.1, 3306, processwire, root, root). The database must exist and be empty.
 *
 * The script runs the steps in separate PHP processes, because ProcessWire can only be bootstrapped once per
 * process and some modules (e.g. LanguageSupport) are only available after a new bootstrap.
 *
 * Copyright (c) 2023 juergenweb
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

$root = rtrim((string)($argv[1] ?? ''), '/');
$step = (string)($argv[3] ?? 'all');
$language = (string)($argv[2] ?? 'default');
$moduleSource = dirname(__DIR__, 2);

if ($root === '' || !is_file("$root/index.php") || !is_dir("$root/wire")) {
    fwrite(STDERR, "Usage: php install-processwire.php <processwire root> [default|de]\n");
    exit(2);
}

$db = [
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => getenv('DB_PORT') ?: '3306',
    'name' => getenv('DB_NAME') ?: 'processwire',
    'user' => getenv('DB_USER') ?: 'root',
    'pass' => getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : 'root',
];

/**
 * Run one step in a new PHP process
 */
$runStep = function (string $step, string $root, string $language): void {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' '
        . escapeshellarg($root) . ' ' . escapeshellarg($language) . ' ' . escapeshellarg($step);
    passthru($command, $code);
    if ($code !== 0) {
        fwrite(STDERR, "Step \"$step\" failed with exit code $code\n");
        exit($code);
    }
};

/**
 * Bootstrap ProcessWire as superuser
 */
$bootProcessWire = function (string $root): \ProcessWire\ProcessWire {
    include "$root/index.php";
    $wire = \ProcessWire\wire();
    $wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));
    return $wire;
};

/**
 * Get the SQL of the ProcessWire core tables (older versions: wire/core/install.sql, newer versions: a function
 * in install.php, which cannot be included, because it would run the installer)
 */
$coreInstallSql = function (string $root): string {
    if (is_file("$root/wire/core/install.sql")) {
        return (string)file_get_contents("$root/wire/core/install.sql");
    }
    $source = (string)file_get_contents("$root/install.php");
    $start = strpos($source, 'function ProcessWireCoreInstallSql');
    if ($start === false) {
        throw new RuntimeException('Core SQL not found in this ProcessWire version');
    }
    // extract the function by counting the braces of its PHP tokens
    $tokens = token_get_all('<?php ' . substr($source, $start));
    $code = '';
    $depth = 0;
    $started = false;
    foreach (array_slice($tokens, 1) as $token) {
        $text = is_array($token) ? $token[1] : $token;
        $code .= $text;
        $opens = is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true);
        if ($text === '{' || $opens) {
            $depth++;
            $started = true;
        } elseif ($text === '}') {
            $depth--;
            if ($started && $depth === 0) {
                break;
            }
        }
    }
    $file = tempnam(sys_get_temp_dir(), 'pwsql') . '.php';
    file_put_contents($file, "<?php\nnamespace ProcessWire;\n" . $code . "\n");
    require $file;
    unlink($file);
    return \ProcessWire\ProcessWireCoreInstallSql();
};

/**
 * Copy a directory recursively (without .git, vendor and node_modules)
 */
$copyDirectory = function (string $from, string $to) use (&$copyDirectory): void {
    if (!is_dir($to)) {
        mkdir($to, 0755, true);
    }
    foreach (scandir($from) as $item) {
        if (in_array($item, ['.', '..', '.git', 'vendor', 'node_modules'], true)) {
            continue;
        }
        $source = "$from/$item";
        if (is_dir($source)) {
            $copyDirectory($source, "$to/$item");
        } else {
            copy($source, "$to/$item");
        }
    }
};

switch ($step) {
    case 'all':
        foreach (['files', 'modules', 'configure', 'info'] as $next) {
            $runStep($next, $root, $language);
        }
        break;

    case 'files':
        // site profile, database, config and the module
        if (!is_dir("$root/site") && is_dir("$root/site-blank")) {
            rename("$root/site-blank", "$root/site");
        }
        $backupClass = glob("$root/wire/core/{,*/}WireDatabaseBackup.php", GLOB_BRACE)[0] ?? '';
        require $backupClass;
        $coreSql = tempnam(sys_get_temp_dir(), 'pwcore');
        file_put_contents($coreSql, $coreInstallSql($root));

        $pdo = new PDO(
            "mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset=utf8mb4",
            $db['user'],
            $db['pass']
        );
        $backup = new \ProcessWire\WireDatabaseBackup();
        $backup->setDatabase($pdo);
        $ok = $backup->restoreMerge($coreSql, "$root/site/install/install.sql", [
            'findReplaceCreateTable' => [
                'ENGINE=MyISAM' => 'ENGINE=InnoDB',
                'CHARSET=utf8;' => 'CHARSET=utf8mb4;',
                '(255)' => '(191)',
                '(250)' => '(191)',
            ],
        ]);
        unlink($coreSql);
        if (!$ok) {
            fwrite(STDERR, implode("\n", $backup->errors()) . "\n");
            exit(1);
        }

        $salt = bin2hex(random_bytes(16));
        file_put_contents("$root/site/config.php", "\n" . implode("\n", [
            "\$config->dbHost = '{$db['host']}';",
            "\$config->dbPort = '{$db['port']}';",
            "\$config->dbName = '{$db['name']}';",
            "\$config->dbUser = '{$db['user']}';",
            "\$config->dbPass = '{$db['pass']}';",
            "\$config->dbCharset = 'utf8mb4';",
            "\$config->dbEngine = 'InnoDB';",
            "\$config->userAuthSalt = '$salt';",
            "\$config->tableSalt = '$salt';",
            "\$config->chmodDir = '0755';",
            "\$config->chmodFile = '0644';",
            "\$config->timezone = 'Europe/Vienna';",
            "\$config->httpHosts = ['localhost'];",
            "\$config->debug = true;",
            "\$config->installed = " . time() . ';',
        ]) . "\n", FILE_APPEND);
        foreach (['cache', 'logs', 'sessions', 'files'] as $dir) {
            @mkdir("$root/site/assets/$dir", 0755, true);
        }

        // a real copy (no symlink), otherwise the translations of the module are not found
        $copyDirectory($moduleSource, "$root/site/modules/JkPublishPages");
        echo "Files: ProcessWire installed, module copied\n";
        break;

    case 'modules':
        $wire = $bootProcessWire($root);
        $wire->modules->refresh();
        foreach (['LazyCron', 'WireTests', 'LanguageSupport', 'JkPublishPages'] as $name) {
            if ($wire->modules->isInstalled($name)) {
                continue;
            }
            if (!$wire->modules->getModuleFile($name)) {
                echo "Modules: $name is not available in this ProcessWire version\n";
                continue;
            }
            $wire->modules->install($name);
            echo "Modules: $name installed\n";
        }
        break;

    case 'configure':
        $wire = $bootProcessWire($root);

        // German language with the translation file of the module
        if ($wire->languages) {
            $german = $wire->languages->get('name=de');
            if (!$german->id) {
                $german = $wire->languages->add('de');
                $german->title = 'Deutsch';
                $german->save();
            }
            $dir = $wire->config->paths->files . $german->id . '/';
            @mkdir($dir, 0755, true);
            $json = 'site--modules--jkpublishpages--jkpublishpages-module.json';
            copy("$root/site/modules/JkPublishPages/RockLanguage/DE/$json", $dir . $json);
            echo "Configure: language \"de\" with the translation of the module\n";

            if ($language === 'de') {
                $superuser = $wire->users->get($wire->config->superUserPageID);
                $superuser->of(false);
                $superuser->language = $german;
                $superuser->save();
                echo "Configure: admin language of the superuser is \"de\"\n";
            }
        }

        // add the publishing fields to a template via the module configuration (like the admin does)
        $data = $wire->modules->getConfig('JkPublishPages');
        $data['input_templates'] = ['basic-page'];
        $wire->modules->saveConfig('JkPublishPages', $data);
        $hasFields = $wire->templates->get('basic-page')->hasField('jk_publish_from');
        echo 'Configure: publishing fields added to basic-page: ' . ($hasFields ? 'yes' : 'NO') . "\n";
        if (!$hasFields) {
            exit(1);
        }
        break;

    case 'info':
        $wire = $bootProcessWire($root);
        echo 'Info: ProcessWire ' . $wire->config->version
            . ', JkPublishPages ' . $wire->modules->formatVersion($wire->modules->getModuleInfoProperty(
                'JkPublishPages',
                'version'
            ))
            . ', PHP ' . PHP_VERSION . "\n";
        break;

    default:
        fwrite(STDERR, "Unknown step: $step\n");
        exit(2);
}
