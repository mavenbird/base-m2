<?php
namespace Mavenbird\Core\Plugin\Guard;

use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Mavenbird\Core\Model\LicenseGuard;
use Mavenbird\Core\Model\LicenseGuardHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * One generic plugin class, attached from each module's etc/di.xml to the classes of that module that must stop
 * when the license is not active (cron jobs, console commands, GraphQL resolvers, blocks, helpers).
 * The module is taken from the namespace of the intercepted class; all decisions are made by LicenseGuard.
 */
class Generic
{
    private $guard;

    public function __construct(LicenseGuard $guard)
    {
        $this->guard = $guard;
    }

    private function allowed($subject): bool
    {
        $module = LicenseGuardHelper::moduleFromClass(get_class($subject));
        return $module === null || $this->guard->isActive($module);
    }

    /** Cron job: do nothing. */
    public function aroundExecute($subject, callable $proceed, ...$args)
    {
        return $this->allowed($subject) ? $proceed(...$args) : null;
    }

    /** Console command (Command::run is public; execute() is protected): print the message and fail. */
    public function aroundRun($subject, callable $proceed, InputInterface $input, OutputInterface $output)
    {
        if ($this->allowed($subject)) {
            return $proceed($input, $output);
        }
        $output->writeln('<error>' . LicenseGuardHelper::MESSAGE_403 . '</error>');
        return 1;
    }

    /** GraphQL resolver: 403. */
    public function aroundResolve($subject, callable $proceed, ...$args)
    {
        if ($this->allowed($subject)) {
            return $proceed(...$args);
        }
        throw new GraphQlAuthorizationException(__(LicenseGuardHelper::MESSAGE_403));
    }

    /** Block: renders nothing (storefront shows no error). */
    public function aroundToHtml($subject, callable $proceed)
    {
        return $this->allowed($subject) ? $proceed() : '';
    }

    /** Helper / model "is enabled" style methods: report disabled. */
    public function aroundIsEnabled($subject, callable $proceed, ...$args)
    {
        return $this->allowed($subject) ? $proceed(...$args) : false;
    }
}
