<?php

/*
 * Installation script
 * 29/04/25 CB getDbVersion and getVersion
 * 14/06/25 CB add link to dashboard
 * 31/07/25 CB this->version_required
 * 09/08/25 CB ra_mail_lists / emails_outstanding
 * 06/04/26 CB add mail_list/description
 * 15/08/26 CB add send_after and is_scheduled to ra_mail_shots
 * 05/09/26 CB remove JFactory, obtain DatabaseInterface from Joomla, fix deleteFolder
 *             add mail_shots / reply_to
 * 22/08/26 CB depencies on tool plugins
 * 03/10/26 CB use PluginHelp for dependencies (not ComponentHelper)
 * 04/10/16 CB correct syntax for plugin checks
 * 21/10/26 CB remove dependecy checks (moved to package); remove echo statements
 * 21/12/26 Claude quiet, as in com_ra_tools: versions and links are reported by the package script;
 *          a column is reported only when it is added; unused helpers removed
 */
\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

class Com_Ra_mailmanInstallerScript {

    private $db;
    /** @var string|null  The version installed before this update, read in preflight */
    private $previousVersion;

    private function getDatabase(): DatabaseInterface {
        if ($this->db === null) {
            $this->db = Factory::getContainer()->get(DatabaseInterface::class);
        }

        return $this->db;
    }

    private function message(string $message, string $type = 'message'): void {
        Factory::getApplication()->enqueueMessage($message, $type);
    }

    private function fail(string $message): bool {
        $this->message($message, 'error');
        Log::add($message, Log::ERROR, 'jerror');

        return false;
    }

    /** Add a column if it is missing; one message if it is added */
    private function addColumn(string $table, string $column, string $details): bool {
        $db = $this->getDatabase();
        if (array_key_exists($column, $db->getTableColumns('#__' . $table, false))) {
            return true;
        }
        try {
            $db->setQuery('ALTER TABLE ' . $db->quoteName('#__' . $table) . ' ADD ' . $db->quoteName($column) . ' ' . $details)->execute();
        } catch (\Throwable $exception) {
            return $this->fail('Installer failed to add ' . $table . '.' . $column . ': ' . $exception->getMessage());
        }
        $this->message('Database: ' . $table . '.' . $column . ' added');

        return true;
    }

    /** The version in com_ra_mailman's manifest cache, or null if it isn't recorded */
    private function getVersion(): ?string {
        $db = $this->getDatabase();
        $type = 'component';
        $element = 'com_ra_mailman';
        $query = $db->getQuery(true)
                ->select($db->quoteName('manifest_cache'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = :type')
                ->where($db->quoteName('element') . ' = :element')
                ->bind(':type', $type, ParameterType::STRING)
                ->bind(':element', $element, ParameterType::STRING);
        $data = json_decode((string) $db->setQuery($query)->loadResult());

        return (is_object($data) && isset($data->version)) ? (string) $data->version : null;
    }

    public function install($parent): bool {
        return true;
    }

    public function uninstall($parent): bool {
        return true;
    }

    public function update($parent): bool {
        // Runs on every update; safe whether or not the column already exists
        return $this->addColumn('ra_mail_shots', 'reply_to', 'VARCHAR(255) NULL AFTER date_sent');
    }

    public function postflight($type, $parent) {
        return true;
    }

    public function preflight($type, $parent): bool {
        if ($type !== 'update') {
            return true;
        }

        $this->previousVersion = $this->getVersion();
        if ($this->previousVersion === null || version_compare($this->previousVersion, '5.1.3', 'le')) {
            $this->addColumn('ra_profiles', 'membershipNo', 'VARCHAR(64) NULL DEFAULT "" AFTER home_group');
        }

        return true;
    }

}
