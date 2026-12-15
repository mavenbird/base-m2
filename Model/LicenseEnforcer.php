<?php
namespace Mavenbird\Core\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Dir;
use Magento\Framework\Module\Dir\Reader;

/**
 * Switches a blocked module off for real: every "enable*" config field of the module's sections is saved as 0
 * (all scopes), so the module is disabled at once when the cron sees the block, without anyone saving the
 * configuration page. The paths are read from the module's own etc/adminhtml/system.xml.
 */
class LicenseEnforcer
{
    private $moduleReader;
    private $resource;

    public function __construct(Reader $moduleReader, ResourceConnection $resource)
    {
        $this->moduleReader = $moduleReader;
        $this->resource = $resource;
    }

    public function disable(string $moduleName): void
    {
        $paths = $this->enablePaths($moduleName);
        if (!$paths) {
            return;
        }
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('core_config_data');

        // existing rows of any scope
        $connection->update($table, ['value' => '0'], ['path IN (?)' => $paths, 'value <> ?' => '0']);

        // default scope row (the config.xml default may be "1" when no row exists)
        foreach ($paths as $path) {
            $exists = $connection->fetchOne(
                $connection->select()->from($table, 'config_id')
                    ->where('path = ?', $path)->where('scope = ?', 'default')->where('scope_id = ?', 0)
            );
            if (!$exists) {
                $connection->insert($table, ['scope' => 'default', 'scope_id' => 0, 'path' => $path, 'value' => '0']);
            }
        }
    }

    /** @return string[] */
    private function enablePaths(string $moduleName): array
    {
        $file = $this->moduleReader->getModuleDir(Dir::MODULE_ETC_DIR, $moduleName) . '/adminhtml/system.xml';
        if (!is_file($file)) {
            return [];
        }
        $xml = @simplexml_load_file($file);
        if (!$xml || !isset($xml->system->section)) {
            return [];
        }
        $paths = [];
        foreach ($xml->system->section as $section) {
            if (strpos((string)$section->resource, $moduleName . '::') !== 0) {
                continue;
            }
            $this->collect($section, (string)$section['id'], $paths);
        }
        return array_values(array_unique($paths));
    }

    private function collect(\SimpleXMLElement $node, string $prefix, array &$paths): void
    {
        foreach ($node->group as $group) {
            $groupPath = $prefix . '/' . (string)$group['id'];
            foreach ($group->field as $field) {
                if (LicenseGuardHelper::isEnableField((string)$field['id'], trim((string)$field->label))) {
                    $paths[] = $groupPath . '/' . (string)$field['id'];
                }
            }
            $this->collect($group, $groupPath, $paths);
        }
    }
}
