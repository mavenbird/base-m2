<?php
namespace Mavenbird\Core\Plugin\Webapi;

use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Webapi\Controller\Rest\Router;
use Magento\Webapi\Controller\Rest\Router\Route;
use Mavenbird\Core\Model\LicenseGuard;
use Mavenbird\Core\Model\LicenseGuardHelper;

/**
 * REST: a route whose service class belongs to a Mavenbird module with a non-active license answers 403.
 * Covers every REST endpoint of every Mavenbird module (etc/webapi.xml) from this one place.
 */
class RestRouterGuard
{
    private $guard;

    public function __construct(LicenseGuard $guard)
    {
        $this->guard = $guard;
    }

    public function afterMatch(Router $subject, $route)
    {
        if ($route instanceof Route) {
            $module = LicenseGuardHelper::moduleFromClass((string)$route->getServiceClass());
            if ($module !== null && !$this->guard->isActive($module)) {
                throw new WebapiException(__(LicenseGuardHelper::MESSAGE_403), 0, 403);
            }
        }
        return $route;
    }
}
