<?php
namespace Mavenbird\Core\Cron;

use Magento\Store\Model\StoreManagerInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\User\Model\UserFactory;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\UrlInterface;
use Psr\Log\LoggerInterface;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\Module\PackageInfo;
use Magento\AdminNotification\Model\Inbox;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Store\Model\ScopeInterface;
use Magento\Email\Model\Template\Config as EmailConfig;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Mavenbird\Core\Helper\License as LicenseHelper;
use Mavenbird\Core\Model\LicenseGuard;
use Mavenbird\Core\Model\LicenseEnforcer;

class LicenseValidate
{
    const API_URL = 'https://mbnew-store.mavenbird.in/rest/V1/license/validate';
    const API_BATCH_URL = 'https://mbnew-store.mavenbird.in/rest/V1/license/validate-batch';

    protected $storeManager;
    protected $scopeConfig;
    protected $userFactory;
    protected $curl;
    protected $urlBuilder;
    protected $logger;
    protected $moduleList;
    protected $adminNotificationInbox;
    protected $configWriter;
    protected $encryptor;
    protected $transportBuilder;
    protected $state;
    protected $productMetadata;
    protected $packageInfo;
    protected $licenseHelper;
    protected $licenseGuard;
    protected $reinitableConfig;
    protected $licenseEnforcer;

    public function __construct(
        StoreManagerInterface $storeManager,
        ScopeConfigInterface $scopeConfig,
        UserFactory $userFactory,
        Curl $curl,
        UrlInterface $urlBuilder,
        LoggerInterface $logger,
        ModuleListInterface $moduleList,
        Inbox $adminNotificationInbox,
        WriterInterface $configWriter,
        EncryptorInterface $encryptor,
        TransportBuilder $transportBuilder,
        State $state,
        ProductMetadataInterface $productMetadata,
        PackageInfo $packageInfo,
        LicenseHelper $licenseHelper,
        LicenseGuard $licenseGuard,
        ReinitableConfigInterface $reinitableConfig,
        LicenseEnforcer $licenseEnforcer
    ) {
        $this->licenseEnforcer = $licenseEnforcer;
        $this->licenseGuard = $licenseGuard;
        $this->reinitableConfig = $reinitableConfig;
        $this->storeManager = $storeManager;
        $this->scopeConfig = $scopeConfig;
        $this->userFactory = $userFactory;
        $this->curl = $curl;
        $this->urlBuilder = $urlBuilder;
        $this->logger = $logger;
        $this->moduleList = $moduleList;
        $this->adminNotificationInbox = $adminNotificationInbox;
        $this->configWriter = $configWriter;
        $this->encryptor = $encryptor;
        $this->transportBuilder = $transportBuilder;
        $this->state = $state;
        $this->productMetadata = $productMetadata;
        $this->packageInfo = $packageInfo;
        $this->licenseHelper = $licenseHelper;
    }

    public function execute()
    {
        $this->logger->info('LicenseValidate cron job started');

        $mavenbirdModules = [];
        foreach ($this->moduleList->getAll() as $module) {
            if (strpos($module['name'], 'Mavenbird_') === 0) {
                $mavenbirdModules[] = $module['name'];
            }
        }

        if (empty($mavenbirdModules)) {
            $this->logger->info('No Mavenbird modules found for license validation.');
            return;
        }

        // Load existing config data (one path for all)
        $configPath = 'mavenbird_license_status/mavenbird';
        $existingJson = $this->scopeConfig->getValue($configPath) ?? '{}';
        $existingData = json_decode($existingJson, true) ?? [];

        try {
            $keys = $this->licenseHelper->getKeys();
            $timestamp = time();
            $common = $this->buildCommonPayload($timestamp);

            // One call for all modules; older license servers answer 404/405, then each module is asked on its own.
            $response = $this->requestBatch($common, $mavenbirdModules, $keys);
            if ($response === null) {
                $response = $this->requestEach($common, $mavenbirdModules, $keys);
            }
        } catch (\Exception $e) {
            $this->logger->error('License check failed: ' . $e->getMessage());
            $response = ['results' => [], 'modules' => null, 'license_info' => null];
        }

        $accepted = 0;
        $states = [];
        // The guard's own domain value (host of the base URL) is what gets sealed
        $guardDomain = $this->licenseGuard->getDomain();
        foreach ($response['results'] as $moduleName => $result) {
            try {
                if (!$this->isGenuine((string)$moduleName, $result, $keys, $common['customerDomain'], $timestamp)) {
                    continue;
                }

                $status = $result['status'] ?? 'unknown';
                if (!in_array($status, ['valid', 'warning', 'blocked'], true)) {
                    continue; // unusable answer: keep the last known status
                }
                $block = !empty($result['block_module']) || $status === 'blocked';
                $attemptCount = isset($result['attempt_count']) ? (int)$result['attempt_count'] : null;
                $messageHtml = $result['message'] ?? null;

                // Encrypt status and attempt
                $encryptedStatus = $this->encryptor->encrypt($status);
                $encryptedAttempts = $attemptCount !== null ? $this->encryptor->encrypt((string)$attemptCount) : null;

                // Save in the unified config key; checked_at starts the grace period of the Core helper
                $key = strtolower($moduleName);
                // block, domain and seal make the record tamper-proof; the same record goes to the DB table (guard).
                $seal = $this->licenseGuard->seal($key, $status, $block, $timestamp, $guardDomain);
                $existingData[$key] = [
                    'status' => $encryptedStatus,
                    'attempt_count' => $encryptedAttempts,
                    'message' => $messageHtml,
                    'checked_at' => $timestamp,
                    'block' => $block ? 1 : 0,
                    'domain' => $guardDomain,
                    'seal' => $seal,
                    'signature' => (string)($result['signature'] ?? ''), // the server's signed answer, kept as evidence
                ];
                $states[$key] = [
                    'status' => $status,
                    'block' => $block,
                    'checked_at' => $timestamp,
                    'domain' => $guardDomain,
                    'seal' => $seal,
                ];
                $accepted++;
            } catch (\Exception $e) {
                $this->logger->error("License check failed for $moduleName: " . $e->getMessage());
            }
        }

        if ($accepted > 0) {
            // Also load old modules data if exists to merge
            $modules = $response['modules'] ?? null;
            $configPathModules = 'mavenbird_license/mavenbird/modules';

            // Always clear old value if exists
            $this->configWriter->delete($configPathModules);

            if (!empty($modules)) {
                $this->configWriter->save($configPathModules, json_encode($modules));
            }

            // license_info
            $licenseInfo = $response['license_info'] ?? null;
            $configPathlicenseInfo = 'mavenbird_license/mavenbird/license_info';

            // Always clear old value if exists
            $this->configWriter->delete($configPathlicenseInfo);

            if (!empty($licenseInfo)) {
                // Save the HTML directly, no json_encode
                $this->configWriter->save($configPathlicenseInfo, $licenseInfo);
            }
        }

        // Records written by an older Core carry no seal: seal them once (only while no sealed record exists yet,
        // so a seal that is stripped by hand later cannot be re-issued here).
        try {
            if (!$this->licenseGuard->hasSealedRows()) {
                foreach ($existingData as $legacyKey => $legacy) {
                    if (isset($states[$legacyKey]) || !empty($legacy['seal'])) {
                        continue;
                    }
                    $legacyStatus = (string)$this->encryptor->decrypt($legacy['status'] ?? '');
                    if (!in_array($legacyStatus, ['valid', 'warning', 'blocked'], true)) {
                        continue;
                    }
                    $legacyBlock = $legacyStatus === 'blocked';
                    $legacyAt = (int)($legacy['checked_at'] ?? 0);
                    $legacySeal = $this->licenseGuard->seal($legacyKey, $legacyStatus, $legacyBlock, $legacyAt, $guardDomain);
                    $existingData[$legacyKey]['block'] = $legacyBlock ? 1 : 0;
                    $existingData[$legacyKey]['domain'] = $guardDomain;
                    $existingData[$legacyKey]['seal'] = $legacySeal;
                    $states[$legacyKey] = [
                        'status' => $legacyStatus,
                        'block' => $legacyBlock,
                        'checked_at' => $legacyAt,
                        'domain' => $guardDomain,
                        'seal' => $legacySeal,
                    ];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('License state migration failed: ' . $e->getMessage());
        }

        // Save merged config + the DB copy, then make the new config visible at once (ConfigWriter does not clean
        // the config cache; without this the new status would only show after a manual cache flush).
        $this->configWriter->save($configPath, json_encode($existingData));
        try {
            if (!empty($states)) {
                $this->licenseGuard->storeStates($states);
            }
        } catch (\Throwable $e) {
            $this->logger->error('License state could not be saved: ' . $e->getMessage());
        }
        // Blocked modules are switched off at once: their "Enable" settings are saved as No (no manual save needed)
        try {
            foreach ($mavenbirdModules as $name) {
                $k = strtolower($name);
                if (!empty($states[$k]['block'])) {
                    $this->licenseEnforcer->disable($name);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Could not switch off blocked module settings: ' . $e->getMessage());
        }
        $this->reinitableConfig->reinit();

        // Clear old admin notifications
        $this->adminNotificationInbox->getCollection()
            ->addFieldToFilter('title', ['like' => 'Module license validation%'])
            ->walk('delete');

        // Generate new admin notifications from config
        $blockedModules = [];
        $warningModules = [];

        foreach ($existingData as $moduleKey => $data) {
            $statusEnc = $data['status'] ?? null;
            $attemptEnc = $data['attempt_count'] ?? null;
            $messageHtml = $data['message'] ?? '';

            try {
                $status = $this->encryptor->decrypt($statusEnc);
                $attemptCount = $attemptEnc ? (int)$this->encryptor->decrypt($attemptEnc) : null;
            } catch (\Exception $e) {
                $this->logger->error("Decryption failed for $moduleKey: " . $e->getMessage());
                continue;
            }

            $shortName = str_replace('mavenbird_', '', $moduleKey);
            $label = ucwords(preg_replace('/(?<!^)[A-Z]/', ' $0', $shortName));
            $attemptText = $attemptCount ? " ({$attemptCount} attempts)" : '';
            $label .= $attemptText;

            if ($status === 'blocked') {
                $blockedModules[] = ['label' => $label, 'message' => $messageHtml];
            } elseif ($status === 'warning') {
                $warningModules[] = ['label' => $label, 'message' => $messageHtml];
            }
        }

        // Show notifications
        if (!empty($blockedModules)) {
            $html = '<ul>';
            foreach ($blockedModules as $mod) {
                $html .= '<li><strong>' . $mod['label'] . '</strong>: ' . $mod['message'] . '</li>';
            }
            $html .= '</ul>';

            $this->adminNotificationInbox->addCritical(
                __('Module license validation - Blocked Modules'),
                $html,
                '',
                true
            );
        }

        if (!empty($warningModules)) {
            $html = '<ul>';
            foreach ($warningModules as $mod) {
                $html .= '<li><strong>' . $mod['label'] . '</strong>: ' . $mod['message'] . '</li>';
            }
            $html .= '</ul>';

            $this->adminNotificationInbox->addMajor(
                __('Module license validation - Warning Modules'),
                $html,
                '',
                true
            );
        }

        if (!empty($blockedModules) || !empty($warningModules)) {
            try {
                $this->state->emulateAreaCode(Area::AREA_ADMINHTML, function () use ($blockedModules, $warningModules) {

                    $maxAttempts = 0;
                    foreach (array_merge($blockedModules, $warningModules) as $mod) {
                        $attemptEnc = $existingData[strtolower('mavenbird_' . str_replace(' ', '', $mod['label']))]['attempt_count'] ?? null;
                        if ($attemptEnc) {
                            try {
                                $attempt = (int) $this->encryptor->decrypt($attemptEnc);
                                if ($attempt > $maxAttempts) {
                                    $maxAttempts = $attempt;
                                }
                            } catch (\Exception $e) {
                                $this->logger->error("Failed to decrypt attempt count for email: " . $e->getMessage());
                            }
                        }
                    }
                    $warningHtml = '';
                    foreach ($warningModules as $mod) {
                        $warningHtml .= '<li><strong>' . $mod['label'] . '</strong></li>';
                    }

                    $blockedHtml = '';
                    foreach ($blockedModules as $mod) {
                        $blockedHtml .= '<li><strong>' . $mod['label'] . '</strong></li>';
                    }

                    $adminEmail = $this->scopeConfig->getValue('trans_email/ident_general/email', ScopeInterface::SCOPE_STORE);
                    $adminName = $this->scopeConfig->getValue('trans_email/ident_general/name', ScopeInterface::SCOPE_STORE);

                    $transport = $this->transportBuilder
                        ->setTemplateIdentifier('mavenbird_license_alert')
                        ->setTemplateOptions([
                            'area' => Area::AREA_ADMINHTML,
                            'store' => 0
                        ])
                        ->setTemplateVars([
                            'warning_modules' => $warningHtml,
                            'blocked_modules' => $blockedHtml,
                            'attemptCount' => $maxAttempts,
                            'adminName' => $adminName,
                        ])
                        ->setFromByScope('general') // Uses General Email Sender config
                        ->addTo($adminEmail, $adminName)
                        ->getTransport();

                    $transport->sendMessage();
                });
            } catch (\Exception $e) {
                $this->logger->error('Failed to send license email: ' . $e->getMessage());
            }
        }

        $this->logger->info('LicenseValidate cron job completed');
    }

    /**
     * Store-level fields shared by every module of the request.
     */
    private function buildCommonPayload(int $timestamp): array
    {
        $store = $this->storeManager->getStore();
        $baseUrl = $store->getBaseUrl();
        $adminUser = $this->userFactory->create()->getCollection()->setPageSize(1)->getFirstItem();
        $storeName = $this->scopeConfig->getValue('general/store_information/name') ?: 'Not Set';
        $storeAddress = $this->scopeConfig->getValue('general/store_information/street_line1') ?: 'Not Set';
        $storePhone = $this->scopeConfig->getValue('general/store_information/phone') ?: 'Not Set';

        return [
            "ipAddress"       => $_SERVER['SERVER_ADDR'] ?? '127.0.0.1',
            "country"         => $this->scopeConfig->getValue('general/country/default') ?: 'US',
            "customerEmail"   => $this->scopeConfig->getValue('trans_email/ident_general/email') ?: 'NULL',
            "customerDomain"  => parse_url($baseUrl, PHP_URL_HOST) ?: 'NULL',
            "adminFirstname"  => $adminUser->getFirstname() ?: 'NULL',
            "adminLastname"   => $adminUser->getLastname() ?: 'NULL',
            "adminUsername"   => $adminUser->getUsername() ?: 'NULL',
            "adminEmail"      => $adminUser->getEmail() ?: 'NULL',
            "storeLanguage"   => $this->scopeConfig->getValue('general/locale/code') ?: 'en_US',
            "storeName"       => $storeName,
            "storeAddress"    => $storeAddress,
            "storePhone"      => $storePhone,
            "magentoVersion"  => $this->productMetadata->getVersion(),
            "magentoEdition"  => $this->productMetadata->getEdition(),
            "timestamp"       => $timestamp,
        ];
    }

    /**
     * Per-module part of the request: name, installed version and, when the merchant entered a key, its signature
     * (HMAC-SHA256 of module|domain|timestamp with the key's secret; the secret itself never leaves the store).
     */
    private function buildModuleItem(string $moduleName, array $keys, array $common): array
    {
        $item = [
            "moduleName"    => $moduleName,
            "moduleVersion" => $this->getModuleVersion($moduleName),
        ];
        $key = $keys[strtolower($moduleName)] ?? null;
        if ($key) {
            $item['keyId'] = $key['id'];
            $item['signature'] = hash_hmac(
                'sha256',
                $moduleName . '|' . $common['customerDomain'] . '|' . $common['timestamp'],
                $key['secret']
            );
        }
        return $item;
    }

    private function getModuleVersion(string $moduleName): string
    {
        try {
            $version = $this->packageInfo->getVersion($moduleName);
        } catch (\Throwable $e) {
            $version = null;
        }
        if (!$version) {
            $module = $this->moduleList->getOne($moduleName);
            $version = $module['setup_version'] ?? '';
        }
        return (string)$version;
    }

    /**
     * Ask for all modules in one request.
     *
     * @return array|null results[module => response], modules, license_info; null when the server has no batch API.
     */
    private function requestBatch(array $common, array $moduleNames, array $keys): ?array
    {
        $payload = $common;
        $payload['modules'] = [];
        foreach ($moduleNames as $moduleName) {
            $payload['modules'][] = $this->buildModuleItem($moduleName, $keys, $common);
        }

        [$httpStatus, $data] = $this->post(self::API_BATCH_URL, $payload);
        if ($httpStatus >= 200 && $httpStatus < 300 && is_array($data) && isset($data['results']) && is_array($data['results'])) {
            return [
                'results' => $data['results'],
                'modules' => $data['modules'] ?? null,
                'license_info' => $data['license_info'] ?? null,
            ];
        }

        if (in_array($httpStatus, [400, 404, 405, 501], true) || ($httpStatus >= 200 && $httpStatus < 300)) {
            return null; // No batch API (or an unusable answer): use the one-module-per-call API
        }

        // Rate limit / server error: do not multiply the load, keep the last known status (grace period applies)
        $this->logger->warning("License batch API failed - HTTP $httpStatus");
        return ['results' => [], 'modules' => null, 'license_info' => null];
    }

    /**
     * One request per module (the original protocol, still used when the server has no batch API).
     */
    private function requestEach(array $common, array $moduleNames, array $keys): array
    {
        $response = ['results' => [], 'modules' => null, 'license_info' => null];

        foreach ($moduleNames as $moduleName) {
            try {
                $payload = array_merge($common, $this->buildModuleItem($moduleName, $keys, $common));
                [$httpStatus, $data, $body] = $this->post(self::API_URL, $payload);

                if ($httpStatus >= 200 && $httpStatus < 300) {
                    if (!is_array($data)) {
                        $this->logger->error("JSON decode error for $moduleName response: " . json_last_error_msg());
                        continue;
                    }
                    $response['results'][$moduleName] = $data;
                    $response['modules'] = $data['modules'] ?? null;
                    $response['license_info'] = $data['license_info'] ?? null;
                } else {
                    $this->logger->warning("License API failed for $moduleName - HTTP $httpStatus, Response: $body");
                }
            } catch (\Exception $e) {
                $this->logger->error("License check failed for $moduleName: " . $e->getMessage());
            }
        }
        return $response;
    }

    /**
     * @return array [http status, decoded JSON or null, raw body]
     */
    private function post(string $url, array $payload): array
    {
        $this->logger->debug('License API payload: ' . json_encode($payload));

        $this->curl->addHeader("Content-Type", "application/json");
        $this->curl->addHeader("Accept", "application/json");
        $this->curl->addHeader("User-Agent", "Mozilla/5.0 (compatible; MavenbirdLicenseValidator/1.0)");
        $this->curl->setOption(CURLOPT_FOLLOWLOCATION, true);
        $this->curl->setOption(CURLOPT_COOKIEFILE, "");  // Enable cookie engine
        $this->curl->setOption(CURLOPT_COOKIEJAR, "");
        $this->curl->post($url, json_encode($payload));

        $body = (string)$this->curl->getBody();
        $httpStatus = (int)$this->curl->getStatus();
        $this->logger->debug("License API response: HTTP $httpStatus, Body: $body");

        $data = json_decode($body, true);
        return [$httpStatus, json_last_error() === JSON_ERROR_NONE ? $data : null, $body];
    }

    /**
     * With a license key the answer must carry the server's signature over status|module|domain|our timestamp;
     * a missing or wrong signature (fake server, wrong key) is ignored and the last known status stays.
     * Without a key the answer is accepted as before.
     */
    private function isGenuine(string $moduleName, $result, array $keys, string $domain, int $timestamp): bool
    {
        if (!is_array($result)) {
            return false;
        }
        $key = $keys[strtolower($moduleName)] ?? null;
        if (!$key) {
            return true;
        }

        $expected = hash_hmac(
            'sha256',
            ($result['status'] ?? '') . '|' . $moduleName . '|' . $domain . '|' . $timestamp,
            $key['secret']
        );
        $signature = strtolower((string)($result['signature'] ?? ''));
        if ($signature === '' || !hash_equals($expected, $signature)) {
            $hint = isset($result['signature_error']) ? ' (server says: ' . $result['signature_error'] . ')' : '';
            $this->logger->warning("License response for $moduleName is not signed correctly, ignored$hint");
            return false;
        }
        return true;
    }
}
