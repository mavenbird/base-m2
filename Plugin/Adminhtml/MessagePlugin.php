<?php
namespace Mavenbird\Core\Plugin\Adminhtml;

use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Backend\App\Action;
use Magento\Framework\Encryption\EncryptorInterface;
use Mavenbird\Core\Model\LicenseGuard;
use Mavenbird\Core\Model\LicenseGuardHelper;

/**
 * Admin only: a red notice on every admin page for each Mavenbird module that the license guard has switched off,
 * and a warning for the other license problems. The storefront never shows anything.
 */
class MessagePlugin
{
    protected $scopeConfig;
    protected $moduleList;
    protected $messageManager;
    protected $encryptor;
    protected $guard;
    protected $alreadyProcessed = false;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        ModuleListInterface $moduleList,
        ManagerInterface $messageManager,
        EncryptorInterface $encryptor,
        LicenseGuard $guard
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->moduleList = $moduleList;
        $this->messageManager = $messageManager;
        $this->encryptor = $encryptor;
        $this->guard = $guard;
    }

    public function beforeDispatch(Action $subject, RequestInterface $request)
    {
        if ($this->alreadyProcessed) {
            return;
        }
        $this->alreadyProcessed = true;

        $reported = [];

        // 1. Modules switched off by the guard (blocked by the license server, or the saved status was tampered with)
        foreach ($this->moduleList->getNames() as $moduleName) {
            if (strpos($moduleName, 'Mavenbird_') !== 0 || $moduleName === 'Mavenbird_Core') {
                continue;
            }
            $state = $this->guard->getState($moduleName);
            if (!$state['active']) {
                $reported[strtolower($moduleName)] = true;
                $this->addOnce(
                    'error',
                    '⚠ ' . LicenseGuardHelper::label($moduleName) . ' is disabled. Your license for this domain is not '
                    . 'valid or has been blocked. Please contact Mavenbird support at support@mavenbird.com or renew '
                    . 'your license at https://www.mavenbird.com.'
                );
            } elseif ($state['stale']) {
                $reported[strtolower($moduleName)] = true;
                $this->messageManager->addWarningMessage(
                    'Mavenbird Notice - ' . LicenseGuardHelper::label($moduleName) . ': the license server could not be '
                    . 'reached for more than ' . LicenseGuard::GRACE_DAYS . ' days. The module keeps working; please '
                    . 'check that this server can reach https://store.mavenbird.com.'
                );
            }
        }

        // 2. Server warnings (e.g. "domain not matching, attempt 1 of 3")
        $configPath = LicenseGuard::CONFIG_PATH;
        $statusJson = $this->scopeConfig->getValue($configPath);
        $statusData = is_string($statusJson) ? json_decode($statusJson, true) : [];

        if (empty($statusData)) {
            return;
        }

        foreach ($statusData as $moduleKey => $data) {
            if (isset($reported[$moduleKey])) {
                continue;
            }
            $statusEnc = $data['status'] ?? null;
            $attemptEnc = $data['attempt_count'] ?? null;
            $message = $data['message'] ?? '';

            try {
                $status = $this->encryptor->decrypt($statusEnc);
                $attemptCount = $attemptEnc ? (int)$this->encryptor->decrypt($attemptEnc) : null;
            } catch (\Exception $e) {
                continue;
            }

            $shortName = str_replace('mavenbird_', '', $moduleKey);
            $label = ucwords(preg_replace('/(?<!^)[A-Z]/', ' $0', $shortName));
            $attemptText = $attemptCount ? " ({$attemptCount} attempts)" : '';
            $fullMessage = "Mavenbird Notice - $label: $message$attemptText";

            if ($status === 'warning') {
                $this->addOnce('warning', $fullMessage);
            }
        }
    }

    /**
     * A blocked menu item first adds the notice, then redirects to the dashboard, which adds it again:
     * skip a message that is already waiting in the session.
     */
    private function addOnce(string $type, string $text): void
    {
        foreach ($this->messageManager->getMessages(false)->getItems() as $message) {
            if ($message->getText() === $text) {
                return;
            }
        }
        $type === 'error'
            ? $this->messageManager->addErrorMessage($text)
            : $this->messageManager->addWarningMessage($text);
    }
}
