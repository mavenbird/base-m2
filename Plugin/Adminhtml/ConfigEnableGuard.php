<?php
namespace Mavenbird\Core\Plugin\Adminhtml;

use Magento\Config\Model\Config;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\Structure\Element\Field;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Message\ManagerInterface;
use Mavenbird\Core\Model\LicenseGuard;
use Mavenbird\Core\Model\LicenseGuardHelper;

/**
 * Admin > Stores > Configuration: while a Mavenbird module has no active license, every "Enable ..." field of its
 * section (id starts with "enable": enable, enabled, enable_ai_cron, enabled_admin, ...) shows "No" and is saved
 * as "No", whatever was posted. The module can therefore not be switched on until the license is valid again.
 * One plugin for all modules; the module is taken from the ACL resource of the config section.
 */
class ConfigEnableGuard
{
    private $guard;
    private $structure;
    private $request;
    private $messageManager;

    public function __construct(
        LicenseGuard $guard,
        Structure $structure,
        RequestInterface $request,
        ManagerInterface $messageManager
    ) {
        $this->guard = $guard;
        $this->structure = $structure;
        $this->request = $request;
        $this->messageManager = $messageManager;
    }

    /** Page load: force the "Enable" fields of a blocked module's section to No. */
    public function afterLoad(Config $subject, $result)
    {
        if (!is_array($result)) {
            return $result;
        }
        $section = (string)$this->request->getParam('section');
        $module = $this->blockedModule($section);
        if ($module === null) {
            return $result;
        }
        foreach ($this->enablePaths($section) as $path) {
            $result[$path] = '0';
        }
        return $result;
    }

    /** Save: whatever was posted for the "Enable" fields of a blocked module is saved as No. */
    public function beforeSave(Config $subject)
    {
        $section = (string)$subject->getSection();
        $module = $this->blockedModule($section);
        if ($module === null) {
            return null;
        }
        $groups = $subject->getGroups();
        if (!is_array($groups)) {
            return null;
        }
        $changed = false;
        $groups = $this->disableEnableFields($groups, $changed, array_flip($this->enablePaths($section)), $section);
        if ($changed) {
            $subject->setGroups($groups);
            $this->messageManager->addErrorMessage(
                LicenseGuardHelper::label($module) . ' cannot be enabled: your license for this domain is not valid '
                . 'or has been blocked. Please contact Mavenbird support at support@mavenbird.com or renew your '
                . 'license at https://www.mavenbird.com.'
            );
        }
        return null;
    }

    /** @return string|null module name when the section belongs to a Mavenbird module with a non-active license */
    private function blockedModule(string $section): ?string
    {
        if ($section === '') {
            return null;
        }
        try {
            $element = $this->structure->getElement($section);
            $resource = (string)($element ? $element->getAttribute('resource') : '');
        } catch (\Throwable $e) {
            return null;
        }
        $module = strstr($resource, '::', true);
        if ($module === false || strpos($module, 'Mavenbird_') !== 0 || $module === 'Mavenbird_Core'
            || $this->guard->isActive($module)
        ) {
            return null;
        }
        return $module;
    }

    /** @return string[] config paths (section/group/field) of all "enable*" fields of the section */
    private function enablePaths(string $section): array
    {
        $paths = [];
        try {
            $element = $this->structure->getElement($section);
            $this->collect($element, $paths);
        } catch (\Throwable $e) {
            return [];
        }
        return $paths;
    }

    private function collect($element, array &$paths): void
    {
        if (!is_object($element) || !method_exists($element, 'getChildren')) {
            return;
        }
        foreach ($element->getChildren() as $child) {
            if ($child instanceof Field) {
                if (LicenseGuardHelper::isEnableField((string)$child->getId(), (string)$child->getLabel())) {
                    $paths[] = $child->getPath();
                }
            } else {
                $this->collect($child, $paths);
            }
        }
    }

    private function disableEnableFields(array $groups, bool &$changed, array $enable, string $prefix): array
    {
        foreach ($groups as $groupId => $group) {
            if (!is_array($group)) {
                continue;
            }
            if (isset($group['fields']) && is_array($group['fields'])) {
                foreach ($group['fields'] as $fieldId => $field) {
                    if (isset($enable[$prefix . '/' . $groupId . '/' . $fieldId]) && is_array($field)
                        && array_key_exists('value', $field) && (string)$field['value'] !== '0'
                    ) {
                        $groups[$groupId]['fields'][$fieldId]['value'] = '0';
                        $changed = true;
                    }
                }
            }
            if (isset($group['groups']) && is_array($group['groups'])) {
                $groups[$groupId]['groups'] = $this->disableEnableFields($group['groups'], $changed, $enable, $prefix . '/' . $groupId);
            }
        }
        return $groups;
    }
}
