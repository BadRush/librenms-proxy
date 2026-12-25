<?php

declare(strict_types=1);

namespace BadRush\Proxy\Tests;

use BadRush\Proxy\ProxyServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected string $tempRrdDir;

    protected function setUp(): void
    {
        $this->tempRrdDir = sys_get_temp_dir().'/librenms-proxy-rrd-'.bin2hex(random_bytes(6));
        mkdir($this->tempRrdDir, 0775, true);

        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempRrdDir);

        parent::tearDown();
    }

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            ProxyServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('librenms-proxy.rrd_dir', $this->tempRrdDir);
        $app['config']->set('librenms-proxy.rrdcached_address', null);
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
