<?php

namespace Sudip\PaymentGateway\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Sudip\PaymentGateway\PaymentGatewayServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [PaymentGatewayServiceProvider::class];
    }
}
