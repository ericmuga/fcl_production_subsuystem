<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\FakesExternalServices;
use Tests\Concerns\SeedsEveryTable;
use Tests\TestCase;

/** Opens every GET route of the app, so a new page is covered as soon as it has a route. */
class AllPagesTest extends TestCase
{
    use DatabaseTransactions, FakesExternalServices, SeedsEveryTable;

    /** Framework and package routes, and routes that wait on RabbitMQ. */
    private const SKIP = '#^(_|logout$|api/user$|api/start-queue$|import-receipts-from-queue$)#';

    /** Pages that need more than their plain address. */
    private const QUERY = [
        'idt/receive' => '?from_location=1570&to_location=2055',
        'idt/issue' => '?from_location=1570',
        'planned-orders/scale-reading' => '?plan=PO100&scale=Beheading',
    ];

    /** Pages that answer with something else than 200, and why. */
    private const OTHER_ANSWER = [
        'qa/issue-idt' => 302,   // forwards to idt/issue
        'qa/receive-idt' => 302, // forwards to idt/receive
        'qa/idt-report/{filter?}/{filter2?}' => 302, // forwards to idt/history
    ];

    /** Routes that answer people who are not signed in. Anything else must not. */
    private const OPEN = [
        'GET /', 'POST /', // sign-in page
        'POST api/barcodes-insert', 'POST api/last-insert', // barcode scanner service
        'POST api/v1/save/slaughter-receipts', 'POST api/v1/push/slaughter-lines', 'POST api/v1/publish-dummy-receipts',
    ];

    private function address(string $uri): string
    {
        $path = preg_replace_callback('/\{(\w+)(\?)?\}/', function ($m) use ($uri) {
            if (isset($m[2])) {
                return '';
            }
            $values = [
                'section' => 'slaughter', 'template_no' => 'T100', 'batch_no' => 'B100', 'planNo' => 'PO100', 'batchCode' => 'B100', 'item_code' => 'G1030',
                'id' => $this->ids[str_starts_with($uri, 'combined') ? 'combined_orders' : 'recipe_data_draft'] ?? 1,
            ];

            return $values[$m[1]] ?? '1';
        }, $uri);

        return '/' . trim($path, '/') . (self::QUERY[$uri] ?? '');
    }

    public function testEveryPageOpens()
    {
        config(['combined.enabled' => true]);
        $this->seedEveryTable();
        $this->standInForBusinessCentral();
        $this->useFakeServices();

        $opened = 0;
        $failures = [];
        foreach (app('router')->getRoutes() as $route) {
            $uri = $route->uri();
            if ($route->methods()[0] !== 'GET' || preg_match(self::SKIP, $uri)) {
                continue;
            }
            $response = $this->actingAs($this->user)->get($this->address($uri));
            $opened++;

            $status = $response->getStatusCode();
            if ($status !== (self::OTHER_ANSWER[$uri] ?? 200)) {
                $error = $response->baseResponse->exception ?? null;
                $failures[] = "{$status} {$this->address($uri)} " . ($error ? substr(str_replace("\n", ' ', $error->getMessage()), 0, 300) : $response->headers->get('Location'));
            }
        }

        $this->assertSame([], $failures);
        $this->assertGreaterThan(130, $opened);
    }

    public function testNothingElseIsOpenWithoutLogin()
    {
        $open = [];
        foreach (app('router')->getRoutes() as $route) {
            $name = $route->methods()[0] . ' ' . $route->uri();
            if (preg_match(self::SKIP, $route->uri()) || in_array($name, self::OPEN, true)) {
                continue;
            }
            $response = $this->call($route->methods()[0], $this->address($route->uri()));
            $sentToLogin = $response->isRedirect() && rtrim($response->headers->get('Location'), '/') === rtrim(url('/'), '/');
            if (!$sentToLogin && !in_array($response->getStatusCode(), [401, 403], true)) {
                $open[] = "{$response->getStatusCode()} {$name}";
            }
        }

        $this->assertSame([], $open);
    }
}
