<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication {
        createApplication as bootApplication;
    }

    /**
     * Checked here, before any test trait opens a connection: tests write to
     * the database, so they must never run on the real one, and must never
     * reach Business Central or RabbitMQ.
     */
    public function createApplication()
    {
        $app = $this->bootApplication();

        $database = $app['config']->get('database.connections.sqlsrv.database');
        if (substr((string) $database, -5) !== '-test') {
            throw new \RuntimeException("Tests must use a database ending in '-test', not '{$database}'.");
        }

        foreach (['bc240', 'main'] as $external) {
            $app['config']->set("database.connections.{$external}.host", 'blocked-in-tests.invalid');
            $app['config']->set("database.connections.{$external}.login_timeout", 1); // fail at once, not after 15 seconds
        }
        foreach (['NAV_API_BASE_URL', 'RABBITMQ_HOST', 'SMS_SEND_URL', 'LOGIN_URL'] as $name) {
            if (filter_var(env($name), FILTER_VALIDATE_URL) || ($name === 'RABBITMQ_HOST' && !in_array(env($name), [null, '', 'blocked.invalid'], true))) {
                throw new \RuntimeException("{$name} must be blocked in tests: see phpunit.xml.");
            }
        }

        return $app;
    }
}
