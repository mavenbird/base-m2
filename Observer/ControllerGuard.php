<?php
namespace Mavenbird\Core\Observer;

use Magento\Framework\App\ActionFlag;
use Magento\Framework\App\Action\Action as FrontendAction;
use Magento\Framework\App\Area;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\App\State;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\UrlInterface;
use Mavenbird\Core\Model\LicenseGuard;
use Mavenbird\Core\Model\LicenseGuardHelper;

/**
 * controller_action_predispatch (storefront and admin): a controller of a Mavenbird module whose license is not
 * active is not executed. Storefront / AJAX: HTTP 403. Admin page: back to the dashboard (the red admin notice is
 * shown there by Plugin\Adminhtml\MessagePlugin).
 *
 * One observer for every module - the module is taken from the controller's namespace.
 */
class ControllerGuard implements ObserverInterface
{
    private $guard;
    private $actionFlag;
    private $state;
    private $url;

    public function __construct(
        LicenseGuard $guard,
        ActionFlag $actionFlag,
        State $state,
        UrlInterface $url
    ) {
        $this->guard = $guard;
        $this->actionFlag = $actionFlag;
        $this->state = $state;
        $this->url = $url;
    }

    public function execute(Observer $observer)
    {
        $action = $observer->getEvent()->getData('controller_action');
        $request = $observer->getEvent()->getData('request');
        if (!is_object($action)) {
            return;
        }
        $module = LicenseGuardHelper::moduleFromClass(get_class($action));
        if ($module === null || $this->guard->isActive($module)) {
            return;
        }

        $response = $action->getResponse();
        if (!$response instanceof ResponseInterface) {
            return;
        }
        $this->actionFlag->set('', FrontendAction::FLAG_NO_DISPATCH, true);

        $isAdmin = $this->isAdmin();
        $isAjax = $request && method_exists($request, 'isAjax') && $request->isAjax();
        if ($isAdmin && !$isAjax && method_exists($response, 'setRedirect')) {
            $response->setRedirect($this->url->getUrl('adminhtml/dashboard'));
            return;
        }

        if (method_exists($response, 'setHttpResponseCode')) {
            $response->setHttpResponseCode(403);
        }
        if (method_exists($response, 'setHeader')) {
            $response->setHeader('Content-Type', 'application/json', true);
        }
        if (method_exists($response, 'setBody')) {
            $response->setBody(json_encode(['message' => LicenseGuardHelper::MESSAGE_403]));
        }
    }

    private function isAdmin(): bool
    {
        try {
            return $this->state->getAreaCode() === Area::AREA_ADMINHTML;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
