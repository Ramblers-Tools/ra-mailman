<?php

/*
 * Installation script
 * 18/10/26 CB Created from com_ra_mailman script
 *             Deleted schema updates
 * 21/10/26 CB Updated minimumToolsVersion to 4.0.14
 * 05/11/26 CB Added Schemahelper and ToolsHelper
 * 11/12/26 CB Minimum Joomla 5.4 (was 5.6, which does not exist); recommended PHP 8.3
 * 21/12/26 Claude fewer messages, as in pkg_ra_tools: one line per extension in the package (installed,
 *          updated from/to, or unchanged); progress messages removed, warnings and actions taken kept;
 *          Dashboard and Configure links go to the administrator; unused helpers removed
 */
\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Ramblers\Component\Ra_tools\Site\Helpers\ToolsHelper;

class Pkg_Ra_mailmanInstallerScript {

    private $db;
    private $minimumJoomlaVersion = '5.4';
    private $minimumPHPVersion = JOOMLA_MINIMUM_PHP;
    private $minimumPackagePHPVersion = '8.3';
    private $minimumToolsVersion = '4.5.0';
    /** @var array  name => version of the package and each extension in it, read in preflight */
    private $versionsBefore = [];

    private function getDatabase(): DatabaseInterface {
        if ($this->db === null) {
            $this->db = Factory::getContainer()->get(DatabaseInterface::class);
        }

        return $this->db;
    }

    private function columnExists(string $table, string $column): bool {
        $columns = $this->getDatabase()->getTableColumns('#__' . $table, false);

        return array_key_exists($column, $columns);
    }

    /** Add a column if it is missing; one message if it is added, a warning if that fails */
    private function addColumn(string $table, string $column, string $details): bool {
        if ($this->columnExists($table, $column)) {
            return true;
        }
        $db = $this->getDatabase();
        try {
            $db->setQuery('ALTER TABLE ' . $db->quoteName('#__' . $table) . ' ADD ' . $db->quoteName($column) . ' ' . $details)->execute();
            $this->message('Database: ' . $table . '.' . $column . ' added');
            return true;
        } catch (\Throwable $exception) {
            $this->message('Unable to add ' . $table . '.' . $column . ': ' . $exception->getMessage(), 'warning');
            return false;
        }
    }

    private function fail(string $message): bool {
        $this->message($message, 'error');
        Log::add($message, Log::ERROR, 'jerror');

        return false;
    }

    /** A button built by ToolsHelper, or a plain link if it can't be loaded */
    private function button(string $url, string $text, string $colour = ''): string {
        try {
            if (class_exists(ToolsHelper::class)) {
                return (new ToolsHelper())->buildButton($url, $text, 0, $colour);
            }
        } catch (\Throwable $e) {
            // fall through to a plain link
        }

        return '<a href="' . htmlspecialchars(Uri::root(true) . '/' . $url, ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</a>';
    }

    /**
     * The package and each extension it installs, with the version Joomla has recorded for it
     * (null if it isn't installed). Names as in the package manifest: com_ra_mailman, mod_ra_mailman,
     * plg_ra_mailman.
     *
     * @return  array  name => version|null, the package first
     */
    private function packageVersions($parent): array {
        $versions = ['pkg_ra_mailman' => $this->extensionVersion('package', '', 'pkg_ra_mailman')];
        $manifest = method_exists($parent, 'getManifest') ? $parent->getManifest() : null;
        if (!$manifest instanceof \SimpleXMLElement || !isset($manifest->files->file)) {
            return $versions;
        }
        foreach ($manifest->files->file as $file) {
            $type = (string) $file['type'];
            $id = (string) $file['id'];
            $folder = (string) $file['group'];
            $element = $id;
            if ($type === 'plugin') {
                // plg_ra_mailman (group console) is element ra_mailman
                $element = preg_replace('/^plg_(' . preg_quote($folder, '/') . '_)?/', '', $id);
            }
            $versions[$id] = $this->extensionVersion($type, $folder, $element);
        }

        return $versions;
    }

    /** The version in an extension's manifest cache, or null if it isn't installed */
    private function extensionVersion(string $type, string $folder, string $element): ?string {
        $db = $this->getDatabase();
        $query = $db->getQuery(true)
                ->select($db->quoteName('manifest_cache'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = :type')
                ->where($db->quoteName('element') . ' = :element')
                ->bind(':type', $type, ParameterType::STRING)
                ->bind(':element', $element, ParameterType::STRING);
        if ($type === 'plugin') {
            $query->where($db->quoteName('folder') . ' = :folder')->bind(':folder', $folder, ParameterType::STRING);
        }
        $cache = $db->setQuery($query)->loadResult();
        if ($cache === null) {
            return null;
        }
        $data = json_decode((string) $cache);

        return is_object($data) && isset($data->version) ? (string) $data->version : '';
    }

    /** One message for each extension: installed at, updated from/to, or unchanged at */
    private function reportVersions($parent): void {
        foreach ($this->packageVersions($parent) as $name => $after) {
            $before = $this->versionsBefore[$name] ?? null;
            if ($after === null) {
                $this->message($name . ' is not installed', 'warning');
            } elseif ($before === null) {
                $this->message($name . ' installed at ' . $after);
            } elseif ($before === $after) {
                $this->message($name . ' unchanged at ' . $after);
            } else {
                $this->message($name . ' updated from ' . $before . ' to ' . $after);
            }
        }
    }

    public function install($parent): bool {
        return true;
    }

    private function message(string $message, string $type = 'message'): void {
        Factory::getApplication()->enqueueMessage($message, $type);
    }

    public function uninstall($parent): bool {
        $version = $this->extensionVersion('component', '', 'com_ra_mailman');
        $this->message('RA MailMan uninstalled (com_ra_mailman ' . ($version ?: 'version not recorded') . ')');

        return true;
    }

    public function update($parent): bool {
        return true;
    }

    public function postflight($type, $parent) {
        if ($type == 'uninstall') {
            return true;
        }

        // One line per extension
        $this->reportVersions($parent);

        // Runs on every install/update and is safe to re-run. The 5.1.2 update SQL also
        // adds contact_id, but this covers sites where that file did not run.
        if ($this->addColumn('ra_mail_shots', 'contact_id', 'INT NULL AFTER attachment')) {
            // Older versions stored the contact's email in reply_to; carry it across so
            // existing mailshots keep the contact that was chosen
            if ($this->columnExists('ra_mail_shots', 'reply_to')) {
                try {
                    $this->getDatabase()->setQuery('UPDATE `#__ra_mail_shots` AS s '
                            . 'INNER JOIN `#__users` AS u ON u.email = s.reply_to '
                            . "SET s.contact_id = u.id WHERE s.contact_id IS NULL AND s.reply_to <> ''")->execute();
                } catch (\RuntimeException $exception) {
                    $this->message('Unable to copy reply_to into contact_id: ' . $exception->getMessage(), 'warning');
                }
            }
        } else {
            $this->message('Mailshot Contact override will not be saved until ra_mail_shots.contact_id is added', 'warning');
        }

        $this->message('<b>Useful links</b><br>'
                . $this->button('administrator/index.php?option=com_ra_tools&view=dashboard', 'Dashboard', 'granite') . '<br>'
                . $this->button('administrator/index.php?option=com_config&view=component&component=com_ra_mailman', 'Configure'));
        return true;
    }

    public function preflight($type, $parent): bool {
        if ($type == 'uninstall') {
            return true;
        }
        if (!empty($this->minimumPHPVersion) && version_compare(PHP_VERSION, $this->minimumPHPVersion, '<')) {
            return $this->fail(Text::sprintf('JLIB_INSTALLER_MINIMUM_PHP', $this->minimumPHPVersion));
        }
        if (version_compare(PHP_VERSION, $this->minimumPackagePHPVersion, '<')) {
            $this->message('RA MailMan is recommended for PHP ' . $this->minimumPackagePHPVersion . ' or later; this site is running PHP ' . PHP_VERSION . '.', 'warning');
        }
        if (!empty($this->minimumJoomlaVersion) && version_compare(JVERSION, $this->minimumJoomlaVersion, '<')) {
            return $this->fail(Text::sprintf('JLIB_INSTALLER_MINIMUM_JOOMLA', $this->minimumJoomlaVersion));
        }
        if (!ComponentHelper::isEnabled('com_ra_tools', true)) {
            return $this->fail('RA Mailman requires the enabled component com_ra_tools.');
        }
        $tools_version = $this->extensionVersion('component', '', 'com_ra_tools');
        if ($tools_version === null || $tools_version === '' || version_compare($tools_version, $this->minimumToolsVersion, '<')) {
            return $this->fail('RA Mailman requires com_ra_tools version ' . $this->minimumToolsVersion
                    . ' or later; found ' . ($tools_version ?: 'no readable version') . '.');
        }
        if (!PluginHelper::isEnabled('user', 'ra_profiles')) {
            $this->message('This version of RA MailMan requires the enabled plugin plg_user_ra_profiles.', 'warning');
        }
        if (!PluginHelper::isEnabled('system', 'ra_tools')) {
            $this->message('This version of RA MailMan requires the enabled plugin plg_system_ra_tools.', 'warning');
        }

        // Versions before anything is installed, for the summary in postflight
        $this->versionsBefore = $this->packageVersions($parent);

        return true;
    }

}
