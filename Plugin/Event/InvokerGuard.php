<?php
namespace Mavenbird\Core\Plugin\Event;

use Magento\Framework\Event\Observer;
use Mavenbird\Core\Model\LicenseGuard;
use Mavenbird\Core\Model\LicenseGuardHelper;

/**
 * Observers of a Mavenbird module whose license is not active are not called (all modules, all events, one place).
 */
class InvokerGuard
{
    private $guard;

    public function __construct(LicenseGuard $guard)
    {
        $this->guard = $guard;
    }

    public function aroundDispatch($subject, callable $proceed, array $configuration, Observer $observer)
    {
        $instance = $configuration['instance'] ?? '';
        if (is_string($instance) && strncmp($instance, 'Mavenbird\\', 10) === 0) {
            $module = LicenseGuardHelper::moduleFromClass($instance);
            if ($module !== null && !$this->guard->isActive($module)) {
                return;
            }
        }
        return $proceed($configuration, $observer);
    }
}
