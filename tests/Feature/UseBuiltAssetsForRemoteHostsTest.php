<?php

namespace Tests\Feature;

use App\Http\Middleware\UseBuiltAssetsForRemoteHosts;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UseBuiltAssetsForRemoteHostsTest extends TestCase
{
    #[DataProvider('hosts')]
    public function test_dev_server_is_only_used_for_hosts_on_this_machine(string $url, bool $usesDevServer): void
    {
        $vite = $this->app->make(Vite::class);
        $default = $vite->hotFile();

        (new UseBuiltAssetsForRemoteHosts)->handle(Request::create($url), fn () => new Response);

        $this->assertSame($usesDevServer, $vite->hotFile() === $default);
    }

    public static function hosts(): array
    {
        return [
            'localhost' => ['http://localhost:8090/', true],
            'pixelforge.local' => ['http://pixelforge.local:8090/', true],
            'loopback ip' => ['http://127.0.0.1:8090/', true],
            'ngrok tunnel' => ['https://1bfc-2a00.ngrok-free.app/', false],
            'other public host' => ['https://example.com/', false],
        ];
    }
}
