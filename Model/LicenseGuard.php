<?php
namespace Mavenbird\Core\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Psr\Log\LoggerInterface;

/**
 * Single place that decides whether a Mavenbird module may run. Every module calls
 * LicenseGuard::isActive('Mavenbird_Xyz') (directly or through the generic plugins/observer of this module);
 * no module has its own copy of the logic.
 *
 * What the Core cron saves for each module (see Cron\LicenseValidate):
 *   status, block_module, checked_at, domain  +  a seal = HMAC-SHA256 over them, keyed with a secret derived from
 *   the store's crypt key. The same record lives in 3 places:
 *     1. core_config_data  mavenbird_license_status/mavenbird   (JSON, one entry per module)
 *     2. table mavenbird_license_state                           (one row per module)
 *     3. a cache entry (short lived mirror of 2, so the DB is not read on every request)
 *   A record that is not sealed correctly, or that differs between the places, means "blocked".
 *
 * Not blocked: a module that has never been checked yet (fresh install / before the first cron run),
 * Mavenbird_Core itself, and a store whose license server cannot be reached (grace period: a valid status stays
 * valid, an admin warning appears after GRACE_DAYS).
 */
class LicenseGuard
{
    const CONFIG_PATH = 'mavenbird_license_status/mavenbird';
    const TABLE = 'mavenbird_license_state';
    const CACHE_PREFIX = 'mavenbird_license_guard_';
    const CACHE_TAG = 'MAVENBIRD_LICENSE_GUARD';
    const CACHE_LIFETIME = 600; // the DB copy is compared again at least every 10 minutes
    const GRACE_DAYS = 7;
    const CORE_MODULE = 'mavenbird_core';

    /** @var array<string, array> request level memo: module => state */
    private $memo = [];
    /** @var string|null */
    private $sealKey;
    /** @var bool|null */
    private $dbHasRows;

    private $scopeConfig;
    private $encryptor;
    private $cache;
    private $resource;
    private $deploymentConfig;
    private $logger;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        EncryptorInterface $encryptor,
        CacheInterface $cache,
        ResourceConnection $resource,
        DeploymentConfig $deploymentConfig,
        LoggerInterface $logger
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->cache = $cache;
        $this->resource = $resource;
        $this->deploymentConfig = $deploymentConfig;
        $this->logger = $logger;
    }

    /**
     * May this module run?
     */
    public function isActive(string $moduleName): bool
    {
        return $this->getState($moduleName)['active'];
    }

    /**
     * @return array{active: bool, status: string, tampered: bool, stale: bool}
     *   status: valid|warning|blocked|unknown ; tampered: record missing/forged/mismatching ;
     *   stale: no successful license check for more than GRACE_DAYS (module keeps working, admin gets a warning)
     */
    public function getState(string $moduleName): array
    {
        $key = strtolower(trim($moduleName));
        if ($key === '' || $key === self::CORE_MODULE) {
            return ['active' => true, 'status' => 'valid', 'tampered' => false, 'stale' => false];
        }
        if (!isset($this->memo[$key])) {
            try {
                $this->memo[$key] = $this->evaluate($key);
            } catch (\Throwable $e) {
                // Never take the shop down because of the license layer (e.g. table not created yet).
                $this->logger->warning('Mavenbird license guard failed for ' . $moduleName . ': ' . $e->getMessage());
                $this->memo[$key] = ['active' => true, 'status' => 'unknown', 'tampered' => false, 'stale' => false];
            }
        }
        return $this->memo[$key];
    }

    /**
     * HMAC seal of one record. Public because the cron seals what it saves.
     */
    public function seal(string $moduleKey, string $status, bool $block, int $checkedAt, string $domain): string
    {
        return hash_hmac(
            'sha256',
            implode('|', [strtolower($moduleKey), $status, $block ? 1 : 0, $checkedAt, $domain]),
            $this->getSealKey()
        );
    }

    /**
     * Save the DB copy of the records (config copy is written by the cron, as before) and drop the cache mirror.
     *
     * @param array<string, array{status: string, block: bool, checked_at: int, domain: string, seal: string}> $states
     */
    public function storeStates(array $states): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        foreach ($states as $moduleKey => $s) {
            $connection->insertOnDuplicate(
                $table,
                [
                    'module_name' => strtolower($moduleKey),
                    'status' => $s['status'],
                    'block' => $s['block'] ? 1 : 0,
                    'checked_at' => (int)$s['checked_at'],
                    'domain' => (string)$s['domain'],
                    'seal' => $s['seal'],
                ],
                ['status', 'block', 'checked_at', 'domain', 'seal']
            );
            $this->cache->remove(self::CACHE_PREFIX . strtolower($moduleKey));
        }
        $this->memo = [];
        $this->dbHasRows = null;
    }

    /**
     * True when at least one sealed record exists. Records written by an older Core (no seal) are only trusted
     * and sealed (by the cron) while this is false, so deleting a seal later cannot turn "blocked" into "valid".
     */
    public function hasSealedRows(): bool
    {
        if ($this->dbHasRows === null) {
            $connection = $this->resource->getConnection();
            $this->dbHasRows = (bool)$connection->fetchOne(
                $connection->select()->from($this->resource->getTableName(self::TABLE), ['module_name'])->limit(1)
            );
        }
        return $this->dbHasRows;
    }

    /**
     * Domain used in the records: host of the configured base URL (same value for write and read).
     */
    public function getDomain(): string
    {
        $url = (string)$this->scopeConfig->getValue('web/unsecure/base_url', ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
        return (string)(parse_url($url, PHP_URL_HOST) ?: '');
    }

    /* ---------------------------------------------------------------- internals */

    private function evaluate(string $key): array
    {
        $config = $this->readConfigRecord($key);

        // 2nd place: cache mirror (cheap). 3rd place: DB row, read when the cache is empty.
        $cached = $this->cache->load(self::CACHE_PREFIX . $key);
        if ($cached !== false && $cached !== null && $cached !== '') {
            $other = json_decode((string)$cached, true);
            $other = is_array($other) && !empty($other) ? $other : null; // '{}' = "no record"
        } else {
            $other = $this->readDbRecord($key);
            // only a clean state is cached; a mismatch is checked again on every request
            if ($this->sameRecord($config, $other)) {
                $this->cache->save(
                    json_encode($other ?: new \stdClass()),
                    self::CACHE_PREFIX . $key,
                    [self::CACHE_TAG],
                    self::CACHE_LIFETIME
                );
            }
        }

        if ($config === null && $other === null) {
            // never checked yet: do not break a fresh or just-updated store
            return ['active' => true, 'status' => 'unknown', 'tampered' => false, 'stale' => false];
        }

        // record written by an older Core: accepted until the first cron run of this version seals everything
        if ($config !== null && $config['seal'] === '' && $other === null && !$this->hasSealedRows()) {
            return [
                'active' => $config['status'] !== 'blocked',
                'status' => $config['status'],
                'tampered' => false,
                'stale' => false,
            ];
        }

        if (!$this->sameRecord($config, $other) || !$this->sealIsValid($key, $config)) {
            return ['active' => false, 'status' => 'blocked', 'tampered' => true, 'stale' => false];
        }

        $stale = $config['status'] === 'valid'
            && $config['checked_at'] > 0
            && (time() - $config['checked_at']) > self::GRACE_DAYS * 86400;

        return [
            'active' => !$config['block'] && $config['status'] !== 'blocked',
            'status' => $config['status'],
            'tampered' => false,
            'stale' => $stale,
        ];
    }

    private function readConfigRecord(string $key): ?array
    {
        $json = $this->scopeConfig->getValue(self::CONFIG_PATH, ScopeConfigInterface::SCOPE_TYPE_DEFAULT);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || !isset($data[$key]) || !is_array($data[$key])) {
            return null;
        }
        $row = $data[$key];
        try {
            $status = isset($row['status']) ? (string)$this->encryptor->decrypt($row['status']) : '';
        } catch (\Throwable $e) {
            $status = '';
        }
        if (!in_array($status, ['valid', 'warning', 'blocked'], true)) {
            $status = 'invalid'; // forged / unreadable: never equals the DB copy and is never sealed
        }
        return [
            'status' => $status,
            'block' => !empty($row['block']),
            'checked_at' => (int)($row['checked_at'] ?? 0),
            'domain' => (string)($row['domain'] ?? ''),
            'seal' => (string)($row['seal'] ?? ''),
        ];
    }

    private function readDbRecord(string $key): ?array
    {
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from($this->resource->getTableName(self::TABLE))
                ->where('module_name = ?', $key)
        );
        if (!$row) {
            return null;
        }
        return [
            'status' => (string)$row['status'],
            'block' => (bool)$row['block'],
            'checked_at' => (int)$row['checked_at'],
            'domain' => (string)$row['domain'],
            'seal' => (string)$row['seal'],
        ];
    }

    private function sameRecord(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        return $a['status'] === $b['status']
            && $a['block'] === $b['block']
            && $a['checked_at'] === $b['checked_at']
            && $a['domain'] === $b['domain']
            && hash_equals($a['seal'], $b['seal']);
    }

    private function sealIsValid(string $key, ?array $record): bool
    {
        if ($record === null || $record['seal'] === '' || $record['status'] === 'invalid') {
            return false;
        }
        return hash_equals(
            $this->seal($key, $record['status'], $record['block'], $record['checked_at'], $record['domain']),
            $record['seal']
        );
    }

    private function getSealKey(): string
    {
        if ($this->sealKey === null) {
            $crypt = (string)$this->deploymentConfig->get('crypt/key');
            $keys = preg_split('/\s+/', trim($crypt));
            $this->sealKey = hash('sha256', 'mavenbird-license-guard|' . end($keys));
        }
        return $this->sealKey;
    }
}
