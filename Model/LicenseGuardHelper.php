<?php
namespace Mavenbird\Core\Model;

/**
 * Small static helpers shared by the generic guard plugins/observer (no state, no license logic).
 */
class LicenseGuardHelper
{
    const MESSAGE_403 = '403 – Module license is not active.';

    /**
     * 'Mavenbird\Sms\Controller\Index\Foo\Interceptor' => 'Mavenbird_Sms'; null when the class is not a Mavenbird one.
     */
    public static function moduleFromClass(string $class): ?string
    {
        $parts = explode('\\', ltrim($class, '\\'));
        if (count($parts) < 2 || $parts[0] !== 'Mavenbird') {
            return null;
        }
        return $parts[0] . '_' . $parts[1];
    }

    /** An "Enable" switch of a module config: id starts with "enable" or the label starts with "Enable". */
    public static function isEnableField(string $id, string $label): bool
    {
        return (bool)preg_match('/^enable/i', $id) || (bool)preg_match('/^\s*enable\b/i', $label);
    }

    /**
     * 'Mavenbird_AiProductRecommendation' => 'Ai Product Recommendation'
     */
    public static function label(string $moduleName): string
    {
        $short = preg_replace('/^Mavenbird_/i', '', $moduleName);
        $short = preg_replace('/(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', ' ', (string)$short);
        return ucwords((string)$short);
    }
}
