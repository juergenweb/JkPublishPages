<?php

/**
 * WireTests for the JkPublishPages module (live environment)
 *
 * These tests run inside a real ProcessWire installation with the real database, hooks, templates, languages and
 * web server. They complement the PHPUnit tests in the "tests" folder and only cover what those tests do not:
 *
 * - installation: version, files, fields, field types and the order of the fields in the templates
 * - all hooks of the module are attached
 * - translations: language files of the module and the translations installed in ProcessWire are complete
 * - upgrade from 1.3.15: the configuration of the old version works with the new version
 * - HTTP: JS/CSS are accessible, PHP files and the tests folder are not
 *
 * Run from the ProcessWire root directory:
 *
 *   php index.php test JkPublishPages
 *
 * Requirements: ProcessWire 3.0.267+ with the core module "Wire Tests" installed.
 * The file must stay in the module folder (not in "tests"), because WireTests does not search subfolders of
 * site modules.
 *
 * The tests do not change pages, templates or fields. The module configuration and the session are changed
 * temporarily and restored in finish() - also if a test fails.
 *
 * Copyright (c) 2023 juergenweb
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace ProcessWire;

/**
 * WireTest of the module JkPublishPages
 *
 * The class name is prescribed by WireTests ("WireTest_" + name of the module), so it cannot be in PascalCase.
 */
// phpcs:ignore Squiz.Classes.ValidClassName.NotPascalCase
class WireTest_JkPublishPages extends WireTest
{
    /**
     * Instance of the module
     * @var JkPublishPages|null
     */
    protected $module = null;

    /**
     * Original module configuration as stored in the database (null = not backed up yet)
     * @var array|null
     */
    protected $originalConfig = null;

    /**
     * Original value of the session key "action" (used by version 1.3.15)
     * @var mixed
     */
    protected $originalSessionAction = null;

    /**
     * Names of all fields of the module and their expected Fieldtype
     * @var array
     */
    protected $fieldTypes = [
        'jk_publish_open' => 'FieldtypeFieldsetOpen',
        'jk_publish_from' => 'FieldtypeDatetime',
        'jk_publish_until' => 'FieldtypeDatetime',
        'jk_action_after' => 'FieldtypeOptions',
        'jk_move_child' => 'FieldtypePage',
        'jk_publish_open_END' => 'FieldtypeFieldsetClose',
    ];

    /**
     * Run the tests only if the module is installed
     * @return bool
     */
    public function allow()
    {
        return $this->wire()->modules->isInstalled('JkPublishPages');
    }

    /**
     * Get the module and back up everything the tests change
     * @return void
     */
    public function init()
    {
        $modules = $this->wire()->modules;
        $this->module = $modules->get('JkPublishPages');
        $this->originalConfig = $modules->getConfig('JkPublishPages');
        $this->originalSessionAction = $this->wire()->session->get('action');
    }

    /**
     * Run all tests
     * @return void
     */
    public function execute()
    {
        $this->testInstallation();
        $this->testFields();
        $this->testHooks();
        $this->testLanguageFiles();
        $this->testTranslations();
        $this->testUpgradeFrom1315();
        $this->testHttpAccess();
    }

    /**
     * Restore the module configuration and the session (runs also if a test fails)
     * @return void
     */
    public function finish()
    {
        if ($this->originalConfig !== null) {
            $this->saveConfigWithoutHooks($this->originalConfig);
            $this->check(
                'Original config restored',
                $this->originalConfig,
                $this->wire()->modules->getConfig('JkPublishPages')
            );
        }

        $session = $this->wire()->session;
        if ($this->originalSessionAction === null) {
            $session->remove('action');
        } else {
            $session->set('action', $this->originalSessionAction);
        }
    }

    // -----------------------------------------------------------------------------------------------------------
    // Tests
    // -----------------------------------------------------------------------------------------------------------

    /**
     * Module is installed correctly and all required files exist
     * @return void
     */
    protected function testInstallation()
    {
        $modules = $this->wire()->modules;

        $this->check('Module instance', true, $this->module instanceof JkPublishPages);
        $this->check('Module is autoload', true, (bool)$modules->isAutoload($this->module));
        $this->check('Module is singular', true, (bool)$modules->isSingular($this->module));
        $this->check('Required module LazyCron is installed', true, $modules->isInstalled('LazyCron'));

        $fileVersion = $modules->formatVersion(JkPublishPages::getModuleInfo()['version']);
        $installedVersion = $modules->formatVersion(
            $modules->getModuleInfoProperty('JkPublishPages', 'version')
        );
        $this->check(
            'Installed version matches file version (no pending module refresh)',
            $fileVersion,
            $installedVersion
        );

        $path = $this->wire()->config->paths('JkPublishPages');
        foreach (['JkPublishPages.js', 'JkPublishPages.css', 'JkPublishPagesRules.php'] as $file) {
            $this->check("File exists: $file", true, is_file($path . $file));
        }
        $this->check('Rules class is loaded', true, class_exists(JkPublishPagesRules::class, false));

        $interval = (string)($this->module->get('input_croninterval') ?? '');
        $this->check(
            "Cron interval \"$interval\" is valid",
            true,
            array_key_exists($interval, $this->module->getCronIntervals())
        );
    }

    /**
     * All fields exist with the right type, and they are complete and in the right order in every template
     * @return void
     */
    protected function testFields()
    {
        $fields = $this->wire()->fields;

        foreach ($this->fieldTypes as $name => $type) {
            $field = $fields->get($name);
            $this->check("Field $name exists", true, $field instanceof Field);
            $this->check("Field $name has type $type", $type, $field->type->className());
        }

        // the options of the action select field are the option ids 1-4 used by the cron job
        $actionField = $fields->get('jk_action_after');
        $optionIds = [];
        foreach ($actionField->type->getOptions($actionField) as $option) {
            $optionIds[] = (int)$option->id;
        }
        sort($optionIds);
        $this->check('Field jk_action_after has the options 1-4', [1, 2, 3, 4], $optionIds);

        // every template with module fields must contain all fields: date fields and actions inside the fieldset
        $names = array_keys($this->fieldTypes);
        $count = 0;
        foreach ($this->wire()->templates as $template) {
            $present = array_values(array_filter($names, fn($name) => $template->hasField($name)));
            if (!$present) {
                continue;
            }
            $count++;
            $this->check("Template {$template->name}: all module fields present", $names, $present);

            // order of the fields in the fieldgroup
            $order = [];
            foreach ($template->fieldgroup as $field) {
                $order[] = $field->name;
            }
            $open = array_search('jk_publish_open', $order, true);
            $close = array_search('jk_publish_open_END', $order, true);
            $inside = $open !== false && $close !== false && $open < $close;
            foreach (['jk_publish_from', 'jk_publish_until', 'jk_action_after', 'jk_move_child'] as $name) {
                $position = array_search($name, $order, true);
                if ($position === false || $position <= $open || $position >= $close) {
                    $inside = false;
                }
            }
            $this->check("Template {$template->name}: publishing fields are inside the fieldset", true, $inside);
        }
        $this->li("Fields: $count template(s) with publishing fields checked");
    }

    /**
     * All hooks of the module are attached
     * @return void
     */
    protected function testHooks()
    {
        $interval = (string)$this->module->get('input_croninterval');
        $expected = [
            "LazyCron::$interval" => 'runJkPublishPages',
            'InputfieldDatetime::processInput' => 'validateDates',
            'ProcessPageListRender::getPageLabel' => 'addPublishIcon',
            'InputfieldFieldsetOpen::render' => 'addStatusText',
            'Modules::saveConfig' => 'addRemovePublishingFields',
            'ProcessLanguage::processCSV' => 'addTranslationsToFields',
            'InputfieldPage::getSelectablePages' => 'setPageArrayNew',
            'ProcessPageEdit::buildForm' => 'hideInputfield',
            'Inputfield::render' => 'manipulateLabel',
            'ProcessPageList::ajaxAction' => 'changeStatusPageTree',
            'Pages::publishReady' => 'preventSavingPublishStatus',
            'Pages::unpublishReady' => 'preventSavingUnpublishStatus',
            'Pages::saveReady' => ['checkPublishingPermissions', 'changeStatus'],
            'ProcessPageEdit::execute' => 'extendTitleTag',
        ];

        $attached = $this->getModuleHooks();
        foreach ($expected as $hook => $methods) {
            foreach ((array)$methods as $method) {
                $this->check(
                    "Hook $hook -> $method() is attached",
                    true,
                    in_array($method, $attached[$hook] ?? [], true)
                );
            }
        }

        // the permission check must run before the status change
        $saveReady = $attached['Pages::saveReady'] ?? [];
        $permissionCheck = array_search('checkPublishingPermissions', $saveReady, true);
        $statusChange = array_search('changeStatus', $saveReady, true);
        $this->check(
            'Hook Pages::saveReady: checkPublishingPermissions() runs before changeStatus()',
            true,
            $permissionCheck !== false && $statusChange !== false && $permissionCheck < $statusChange
        );

        // the old hook on every checkbox field (before 1.3.17) must not exist anymore
        $this->check(
            'Old hook InputfieldCheckboxes::render -> addToggle() is removed',
            false,
            in_array('addToggle', $attached['InputfieldCheckboxes::render'] ?? [], true)
        );
    }

    /**
     * The language files of the module (RockLanguage and CSV) contain all texts of the module and no outdated texts
     * @return void
     */
    protected function testLanguageFiles()
    {
        $path = $this->wire()->config->paths('JkPublishPages');
        $hashes = $this->getTextHashes();
        $this->check('Language files: translatable texts found in the module', 0, count($hashes), '<');

        // RockLanguage file (JSON in the format of the ProcessWire translation files)
        foreach (glob($path . 'RockLanguage/*/*.json') ?: [] as $file) {
            $label = 'RockLanguage/' . basename(dirname($file));
            $json = json_decode((string)file_get_contents($file), true);
            $this->check("Language files ($label): valid JSON", true, is_array($json));
            $translations = $json['translations'] ?? [];

            $missing = [];
            foreach ($hashes as $hash => $text) {
                if (trim((string)($translations[$hash]['text'] ?? '')) === '') {
                    $missing[] = $text;
                }
            }
            $this->check("Language files ($label): all " . count($hashes) . ' texts are translated', [], $missing);
            $this->check(
                "Language files ($label): no outdated translations",
                [],
                array_keys(array_diff_key($translations, $hashes))
            );
        }

        // CSV files (columns: en, translation, description, file, hash)
        foreach (glob($path . 'languages/*.csv') ?: [] as $file) {
            $label = 'languages/' . basename($file);
            $rows = [];
            $handle = fopen($file, 'r');
            fgetcsv($handle, 0, ',', '"', '\\'); // header
            while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                if (isset($row[4])) {
                    $rows[$row[4]] = $row[1] ?? '';
                }
            }
            fclose($handle);

            $missing = [];
            foreach ($hashes as $hash => $text) {
                if (trim((string)($rows[$hash] ?? '')) === '') {
                    $missing[] = $text;
                }
            }
            $this->check("Language files ($label): all " . count($hashes) . ' texts are translated', [], $missing);
            $this->check(
                "Language files ($label): no outdated translations",
                [],
                array_keys(array_diff_key($rows, $hashes))
            );
        }
    }

    /**
     * The translations installed in ProcessWire are complete (for every language with a translation file)
     * @return void
     */
    protected function testTranslations()
    {
        $languages = $this->wire()->languages;
        if (!$this->wire()->modules->isInstalled('LanguageSupport') || !$languages) {
            $this->li('Translations: skipped - LanguageSupport is not installed');
            return;
        }

        $file = $this->wire()->config->paths('JkPublishPages') . 'JkPublishPages.module';
        $hashes = $this->getTextHashes();
        $tested = 0;

        foreach ($languages as $language) {
            if ($language->isDefault()) {
                continue;
            }
            $name = $language->name;
            $translator = $language->translator();
            $textdomain = $translator->filenameToTextdomain($file);
            if (!$translator->textdomainFileExists($textdomain)) {
                $this->li("Translations: language \"$name\" has no translation for this module - skipped");
                continue;
            }
            $tested++;

            $missing = [];
            foreach ($hashes as $text) {
                $translation = $translator->getTranslationOrFalse($textdomain, $text);
                if ($translation === false || $translation === '') {
                    $missing[] = $text;
                }
            }
            $this->check("Translations ($name): all " . count($hashes) . ' texts are translated', [], $missing);
            $this->check(
                "Translations ($name): no outdated translations",
                [],
                array_keys(array_diff_key($translator->getTranslations($textdomain), $hashes))
            );
        }
        if (!$tested) {
            $this->li('Translations: no language with a translation file for this module');
        }
    }

    /**
     * The configuration of version 1.3.15 works with the new version
     *
     * Version 1.3.15 saved the template selection on every request in the format [template id => template name]
     * and stored the page tree action in the session key "action". Since 1.3.17 the template selection is a list of
     * template names and the session is not used anymore.
     * @return void
     */
    protected function testUpgradeFrom1315()
    {
        $modules = $this->wire()->modules;
        $templatesBefore = $this->callMethod('getTemplatesWithModuleFields');

        // configuration as stored by version 1.3.15 (without the validation/field hooks of the module)
        $old = array_merge($this->originalConfig ?? [], [
            'input_croninterval' => (string)($this->originalConfig['input_croninterval'] ?? 'everyHour'),
            'input_default_action' => '1',
            'input_templates' => $templatesBefore,
        ]);
        $this->saveConfigWithoutHooks($old);
        $this->check('Upgrade 1.3.15: old config is stored', $old, $modules->getConfig('JkPublishPages'));

        // the config form works and shows the templates that actually contain the fields
        $form = $modules->getModuleConfigInputfields('JkPublishPages');
        $templatesField = $form ? $form->getChildByName('input_templates') : null;
        $this->check('Upgrade 1.3.15: config form is available', true, $templatesField instanceof Inputfield);
        $this->check(
            'Upgrade 1.3.15: config form shows the templates with publishing fields',
            array_values($templatesBefore),
            array_values((array)$templatesField->attr('value'))
        );
        $this->check(
            'Upgrade 1.3.15: toggle link is only in the template selection',
            'data-jkpp-toggle',
            (string)$templatesField->prependMarkup,
            '*='
        );

        // no fields are added or removed by the old config
        $this->check(
            'Upgrade 1.3.15: no fields added or removed',
            $templatesBefore,
            $this->callMethod('getTemplatesWithModuleFields')
        );

        // the cron job finds its candidates with the old config (read only, nothing is processed)
        $this->check(
            'Upgrade 1.3.15: cron job candidates can be found',
            true,
            $this->callMethod('findCandidates') instanceof PageArray
        );

        // a leftover session value of 1.3.15 must not block publishing anymore
        $this->wire()->session->set('action', 'pub');
        $event = $this->wire(new HookEvent(['arguments' => [$this->getTestPage()]]));
        $blocked = false;
        try {
            $this->callMethod('preventSavingPublishStatus', $event);
        } catch (WireException $e) {
            $blocked = true;
        }
        $this->check('Upgrade 1.3.15: leftover session value does not block publishing', false, $blocked);
    }

    /**
     * JS and CSS are accessible via HTTP, PHP files and the tests folder are not
     * @return void
     */
    protected function testHttpAccess()
    {
        $config = $this->wire()->config;
        $host = $config->httpHost ?: (is_array($config->httpHosts) ? (string)reset($config->httpHosts) : '');
        if (!$host) {
            $this->li('HTTP checks skipped: no httpHost configured');
            return;
        }

        $http = $this->wire(new WireHttp());
        $http->setTimeout(5);
        $base = ($config->https ? 'https://' : 'http://') . $host . $config->urls('JkPublishPages');

        $status = (int)$http->status($base . 'JkPublishPages.js');
        if (!$status) {
            $this->li("HTTP checks skipped: $base is not reachable from here");
            return;
        }
        $this->check('HTTP: JkPublishPages.js is accessible', 200, $status);
        $this->check('HTTP: JkPublishPages.css is accessible', 200, (int)$http->status($base . 'JkPublishPages.css'));

        $blocked = [
            'JkPublishPages.module',
            'JkPublishPagesRules.php',
            'JkPublishPages.test.php',
            'tests/bootstrap.php',
            'tests/Unit/DecideTest.php',
            'tests/js/JkPublishPages.test.mjs', // blocked by tests/.htaccess
        ];
        foreach ($blocked as $file) {
            $code = (int)$http->status($base . $file);
            if ($code === 404) {
                $this->li("HTTP: $file does not exist on this server (404)");
                continue;
            }
            $this->check("HTTP: $file is not accessible", 403, $code);
        }
    }

    // -----------------------------------------------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------------------------------------------

    /**
     * Get all translatable texts of the module as [hash => text] (same hash as LanguageTranslator::getTextHash())
     * @return array
     */
    protected function getTextHashes()
    {
        $file = $this->wire()->config->paths('JkPublishPages') . 'JkPublishPages.module';
        $hashes = [];
        $pattern = '/\$this->_\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*\)/';
        if (preg_match_all($pattern, (string)file_get_contents($file), $matches)) {
            foreach ($matches[1] as $text) {
                $text = stripcslashes($text);
                $hashes[md5(str_replace('\\n', "\n", $text))] = $text;
            }
        }
        return $hashes;
    }

    /**
     * Get all hooks of the module as ['Class::method' => [module methods in the order of execution]]
     *
     * The hooks are read from the static hooks of WireHooks, so hooks to classes without an instance
     * (e.g. ProcessLanguage) can be checked too.
     * @return array
     */
    protected function getModuleHooks()
    {
        $hooks = $this->wire()->hooks;
        $property = new \ReflectionProperty($hooks, 'staticHooks');
        $result = [];
        foreach ((array)$property->getValue($hooks) as $class => $methods) {
            foreach ((array)$methods as $method => $items) {
                foreach ((array)$items as $item) {
                    if (($item['toObject'] ?? null) instanceof JkPublishPages) {
                        $result[wireClassName($class, false) . '::' . $method][] = (string)$item['toMethod'];
                    }
                }
            }
        }
        return $result;
    }

    /**
     * Save the module configuration without the hooks of the module (Modules::saveConfig would add or remove
     * the publishing fields of real templates)
     * @param array $data
     * @return void
     */
    protected function saveConfigWithoutHooks(array $data)
    {
        $modules = $this->wire()->modules;
        $configs = $modules->configs;
        if ($configs && method_exists($configs, 'saveConfig')) {
            $configs->saveConfig('JkPublishPages', $data);
        } else {
            $modules->saveConfig('JkPublishPages', $data);
        }
    }

    /**
     * Call a protected method of the module
     * @param string $method
     * @param mixed ...$args
     * @return mixed
     */
    protected function callMethod(string $method, ...$args)
    {
        return (new \ReflectionMethod($this->module, $method))->invoke($this->module, ...$args);
    }
}
