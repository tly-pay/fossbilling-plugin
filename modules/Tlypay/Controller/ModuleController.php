<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Controller;

use Box\Mod\Tlypay\Core\Host;

abstract class ModuleController implements \FOSSBilling\InjectionAwareInterface
{
    public function setDi(\Pimple\Container $di): void
    {
        Host::$di = $di;
    }

    public function getDi(): \Pimple\Container
    {
        return Host::$di;
    }
}
