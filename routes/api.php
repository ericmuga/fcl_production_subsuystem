<?php

use App\Http\Controllers\ApiController;
use App\Http\Controllers\SausageController;
use App\Http\Controllers\SlaughterController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:api')->get('/user', function (Request $request) {
    return $request->user();
});

Route::post('/barcodes-insert', [SausageController::class, 'insertBarcodes']);
Route::post('/last-insert', [SausageController::class, 'lastInsert']);

//public Apis
Route::middleware(['token_check', 'throttle:60,1'])->group(function () {
    Route::post('/v1/fetch-slaughter-data', [ApiController::class, 'getSlaughterData']);
    Route::post('/v1/fetch-missing-slaps', [ApiController::class, 'missingSlapData']);
    Route::post('/v1/fetch-beheading-data', [ApiController::class, 'getBeheadingData']);
    Route::post('/v1/fetch-breaking-data', [ApiController::class, 'getBrakingData']);
    Route::post('/v1/fetch-deboning-data', [ApiController::class, 'getDeboningData']);
    Route::post('/v1/fetch-chopping-data', [ApiController::class, 'getChoppingData']);
    Route::post('/v1/returns/products', [ApiController::class, 'returnIdtProducts']);
    Route::post('/v1/returns/issue-idt', [ApiController::class, 'issueReturnIdt']);
});

// BC -> WMS: released production orders, posted by BC after release / push (Integration Setup WMS-RELEASED-ORDERS)
// Not under the 60/min 'api' group limit: BC sends one request per order, so a bulk release of 79 orders got 429 after 60.
Route::middleware(['token_check', 'throttle:bc-released-orders'])->post('/v1/bc/released-orders', [\App\Http\Controllers\BcReleasedOrdersApiController::class, 'store'])
    ->withoutMiddleware('throttle:api')
    ->name('api.bc.released_orders');

//without token APIS
Route::post('/v1/save/slaughter-receipts', [ApiController::class, 'saveSlaughterReceipts']);
Route::post('/v1/push/slaughter-lines', [ApiController::class, 'pushSlaughterLines']);
Route::post('/v1/publish-dummy-receipts', [SlaughterController::class, 'publishDummyData']);

//run queue
Route::get('/start-queue', function () {
    Artisan::call('queue:consume');
    return response()->json(['status' => 'Queue started']);
});
