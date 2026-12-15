<?php
namespace Mavenbird\Core\Helper;

use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;

class License extends AbstractHelper
{
    const CONFIG_PATH = 'mavenbird_license_status/mavenbird';

    /** Stores > Configuration > Mavenbird Settings > License keys (one "Module_Name=MBL-..." per line, saved encrypted). */
    const KEYS_PATH = 'mavenbird_core/license/keys';

    /**
     * If the license server cannot be reached for longer than this, a "valid" module is shown as "warning"
     * (shorter outages keep the last known status).
     */
    const GRACE_DAYS = 7;

    protected $encryptor;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        EncryptorInterface $encryptor
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
    }

    /**
     * License keys the merchant pasted from My Account, keyed by lower-case module name.
     *
     * @return array<string, array{id: string, secret: string}>
     */
    public function getKeys(): array
    {
        $raw = (string)$this->scopeConfig->getValue(self::KEYS_PATH, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
        if ($raw === '') {
            return [];
        }
        if (stripos($raw, 'MBL-') === false) {
            try {
                $raw = (string)$this->encryptor->decrypt($raw);
            } catch (\Exception $e) {
                return [];
            }
        }

        $keys = [];
        foreach (preg_split('/\R/', $raw) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
                continue;
            }
            [$module, $key] = array_map('trim', explode('=', $line, 2));
            if ($module !== '' && preg_match('/^MBL-([0-9A-Fa-f]{16})-([0-9A-Fa-f]{24})$/', $key, $m)) {
                $keys[strtolower($module)] = ['id' => strtolower($m[1]), 'secret' => strtolower($m[2])];
            }
        }
        return $keys;
    }

    /**
     * Get the license status for a specific module.
     *
     * Returns one of 'valid', 'warning', 'blocked', or null if unknown.
     * If any module has 'warning', and the current module is 'valid', returns 'warning' instead.
     * A 'valid' status older than GRACE_DAYS without a successful check also turns into 'warning'.
     *
     * @param string $moduleName Full module name e.g. Mavenbird_Core
     * @return string|null
     */
  public function getModuleStatus(string $moduleName): ?string
    {
        $licenseJson = $this->scopeConfig->getValue(self::CONFIG_PATH, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
        if (!$licenseJson) {
            return null;
        }

        $licenseData = json_decode($licenseJson, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($licenseData)) {
            return null;
        }

        $moduleKey = strtolower($moduleName);
        if (!isset($licenseData[$moduleKey]['status'])) {
            return null;
        }

        try {
            $status = $this->encryptor->decrypt($licenseData[$moduleKey]['status']);
        } catch (\Exception $e) {
            return null;
        }
        if (!in_array($status, ['valid', 'warning', 'blocked'], true)) {
            return null;
        }

        $checkedAt = (int)($licenseData[$moduleKey]['checked_at'] ?? 0);
        if ($status === 'valid' && $checkedAt > 0 && (time() - $checkedAt) > self::GRACE_DAYS * 86400) {
            $status = 'warning';
        }

        try {
            return $this->encryptor->encrypt($status);
        } catch (\Exception $e) {
            return null;
        }
    }
}
