<?php
namespace Mavenbird\Core\Model;

use Magento\Framework\App\ObjectManager;

/**
 * For Mavenbird plugins/helpers that already exist and must not get a new constructor argument:
 *     use \Mavenbird\Core\Model\LicenseGuardAwareTrait;
 *     if (!$this->isLicenseActive('Mavenbird_Xyz')) { return $result; }
 * The decision itself is always made by LicenseGuard; this only fetches it (lazy, once per object).
 */
trait LicenseGuardAwareTrait
{
    /** @var LicenseGuard|null */
    private $mavenbirdLicenseGuard;

    protected function isLicenseActive(string $moduleName): bool
    {
        if ($this->mavenbirdLicenseGuard === null) {
            $this->mavenbirdLicenseGuard = ObjectManager::getInstance()->get(LicenseGuard::class);
        }
        return $this->mavenbirdLicenseGuard->isActive($moduleName);
    }
}
