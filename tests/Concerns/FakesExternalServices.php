<?php

namespace Tests\Concerns;

use Symfony\Component\Process\Process;

/** Runs tests/Support/fake-services.php and points the app's service URLs at it. */
trait FakesExternalServices
{
    private static ?Process $fakeServices = null;

    private static string $fakeHost = '';

    protected function useFakeServices(): void
    {
        if (!self::$fakeServices) {
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            self::$fakeHost = stream_socket_get_name($socket, false);
            fclose($socket);

            self::$fakeServices = new Process([PHP_BINARY, '-S', self::$fakeHost, base_path('tests/Support/fake-services.php')]);
            self::$fakeServices->start();

            $deadline = microtime(true) + 15;
            while (@file_get_contents('http://' . self::$fakeHost . '/ready') !== 'ok') {
                if (microtime(true) > $deadline) {
                    throw new \RuntimeException('Fake services did not start: ' . self::$fakeServices->getErrorOutput());
                }
                usleep(50000);
            }
        }

        // The scale URLs are "http://<client ip>" + this setting.
        $port = ':' . explode(':', self::$fakeHost)[1];
        config([
            'app.login_api_url' => 'http://' . self::$fakeHost . '/login',
            'app.sms_send_url' => 'http://' . self::$fakeHost . '/sms',
            'app.get_weight_endpoint' => $port . '/scale',
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        self::$fakeServices?->stop(0);
        self::$fakeServices = null;
        parent::tearDownAfterClass();
    }
}
