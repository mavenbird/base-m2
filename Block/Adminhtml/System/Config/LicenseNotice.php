<?php
namespace Mavenbird\Core\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Model\Config\Structure;
use Mavenbird\Core\Model\LicenseGuard;
use Mavenbird\Core\Model\LicenseGuardHelper;

/**
 * Admin only: detailed license message at the top of the configuration page of a Mavenbird module whose license
 * is not active. The module is taken from the ACL resource of the config section (e.g. Mavenbird_Sms::sms).
 */
class LicenseNotice extends Template
{
    private $guard;
    private $structure;

    public function __construct(
        Context $context,
        LicenseGuard $guard,
        Structure $structure,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->guard = $guard;
        $this->structure = $structure;
    }

    protected function _toHtml()
    {
        $section = (string)$this->getRequest()->getParam('section');
        if ($section === '') {
            return '';
        }
        try {
            $element = $this->structure->getElement($section);
            $resource = (string)($element ? $element->getAttribute('resource') : '');
        } catch (\Throwable $e) {
            return '';
        }
        $module = strstr($resource, '::', true);
        if ($module === false || strpos($module, 'Mavenbird_') !== 0 || $module === 'Mavenbird_Core'
            || $this->guard->isActive($module)
        ) {
            return '';
        }

        $domain = $this->guard->getDomain() ?: (string)$this->getRequest()->getHttpHost();
        return '<div class="message message-error error"><div>'
            . '<strong>' . $this->escapeHtml(LicenseGuardHelper::label($module)) . '</strong><br/>'
            . $this->escapeHtml(
                'This module has been disabled because the license check failed for ' . $domain . '. '
                . 'Possible reasons: the module was not purchased, the license is used on another domain, or the '
                . 'license was refunded. To fix this, update your domain in your Mavenbird My Account, or contact '
                . 'support with your order number.'
            )
            . '</div></div>';
    }
}
