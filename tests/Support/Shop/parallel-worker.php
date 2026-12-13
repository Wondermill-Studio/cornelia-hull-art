<?php

/*
 * Not a test and not application code: one separate PHP process that does
 * one thing to the shop at an agreed instant, so that several of them
 * truly run at once (tests/Feature/Shop/ParallelProcessesTest.php).
 * Written by the independent review of Phase 5 work packages 1 and 2.
 *
 *     php parallel-worker.php <start at, unix seconds with fraction> <action> <json arguments>
 *
 * It refuses to run anywhere but the test database.
 */

use App\Events\Shop\OrderPaid;
use App\Listeners\Shop\SendOrderEmails;
use App\Models\Order;
use App\Models\PieceRequest;
use App\Models\Quote;
use App\Models\User;
use App\Payments\Fake\FakeGateway;
use App\Payments\Fake\FakeGatewayControl;
use App\Shop\Checkout\CheckoutSubmission;
use App\Shop\Checkout\CloseCheckout;
use App\Shop\Checkout\LineChange;
use App\Shop\Checkout\LineRequest;
use App\Shop\Checkout\Reconcile;
use App\Shop\Checkout\StartCheckout;
use App\Shop\Orders\PutBackOnSale;
use App\Shop\Orders\RemoveBuyerDetails;
use App\Shop\Orders\Sending;
use App\Shop\Requests\Quotes;
use App\Support\ReadCommittedTransaction;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 3);

require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'cornelia_test') {
    fwrite(STDERR, 'The parallel worker runs only against the test database.');
    exit(9);
}

[, $startAt, $action, $json] = $argv + [null, '0', '', '{}'];
$arguments = json_decode((string) $json, true, 16, JSON_THROW_ON_ERROR);

config([
    'shop.gateway' => 'fake',
    'shop.fake.max_transaction_level' => 0,
    'app.url' => 'https://shop.example.test',
]);

// Connected and warm before the starting gun.
DB::statement('SET SESSION innodb_lock_wait_timeout = 20');

// MariaDB's snapshot isolation off: how MySQL and MariaDB before 11.6 behave.
if (($arguments['snapshot'] ?? null) === 'off') {
    DB::statement('SET SESSION innodb_snapshot_isolation = OFF');
}

// As on a server where READ COMMITTED may not be set (its binary log in
// STATEMENT format): the shop's transactions then truly run at the
// server's own level, REPEATABLE READ.
// Such a server's default is REPEATABLE READ; the host's is READ
// COMMITTED (docs/host-matched-database.md), so the session says so.
if (($arguments['level'] ?? null) === 'cannot-read-committed') {
    ReadCommittedTransaction::pretendItCannotBeSet();
    DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
}
Order::query()->count();

$wait = (float) $startAt - microtime(true);

if ($wait > 0) {
    usleep((int) ($wait * 1_000_000));
}

$began = microtime(true);

try {
    $result = match ($action) {
        'pay' => (function () use ($arguments): array {
            $lines = array_map(fn (array $line): LineRequest => match ($line[0]) {
                'original' => LineRequest::original((int) $line[1]),
                'print' => LineRequest::print((int) $line[1], (int) ($line[2] ?? 1)),
                'made' => LineRequest::madeToOrder((string) $line[1], (int) $line[2]),
            }, $arguments['lines']);

            $submission = new CheckoutSubmission((string) $arguments['key'], $lines);

            // The level the buyer's transaction runs at: READ COMMITTED if the
            // shop asked for it for this transaction, else the server's own.
            // (The engine's own record of it needs a privilege the site's
            // database account does not have.)
            $level = 'server default, '.DB::selectOne('select @@transaction_isolation as level')->level;
            DB::listen(function ($query) use (&$level): void {
                if ($query->sql === 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED') {
                    $level = 'READ COMMITTED';
                }
            });

            // "inside-an-older-transaction": the checkout inside an outer
            // transaction at the server's own level whose snapshot is taken
            // before the wait for the lock. No code of the shop's does this.
            if (($arguments['level'] ?? null) === 'inside-an-older-transaction') {
                config(['shop.fake.max_transaction_level' => 1]);
                $start = DB::transaction(fn () => app(StartCheckout::class)->start($submission));
            } else {
                $start = app(StartCheckout::class)->start($submission);
            }

            return [
                'level' => $level,
                'status' => $start->status->value,
                'order' => $start->order?->id,
                'changes' => array_map(fn (LineChange $change): string => $change->kind->value, $start->changes),
            ];
        })(),
        'deliver' => (function () use ($app, $arguments): array {
            $signed = FakeGatewayControl::signed((int) $arguments['message']);
            $request = Request::create('/payments/fake/messages', 'POST', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_'.strtoupper(str_replace('-', '_', FakeGateway::SIGNATURE_HEADER)) => $signed['signature'],
                'REMOTE_ADDR' => '203.0.113.'.random_int(1, 250),
            ], $signed['body']);

            return ['http' => $app->make(HttpKernel::class)->handle($request)->getStatusCode()];
        })(),
        'reconcile' => (function (): array {
            $report = app(Reconcile::class)->run();

            return ['summary' => $report->summary(), 'unsettled' => $report->unsettled];
        })(),
        'close' => ['closing' => app(CloseCheckout::class)->close(Order::query()->findOrFail((int) $arguments['order']))->name],
        'advance' => (function () use ($arguments): array {
            $start = app(StartCheckout::class)->advance(Order::query()->findOrFail((int) $arguments['order']));

            return ['status' => $start->status->value, 'payAt' => $start->payAt];
        })(),
        // What the studio and a buyer do to an order (work package 5).
        'mark-sent' => (function () use ($arguments): array {
            $order = Order::query()->findOrFail((int) $arguments['order']);
            $sent = app(Sending::class)->markSent($order, array_map(intval(...), $arguments['items']), null, null, true, User::query()->findOrFail((int) $arguments['by']));

            return ['sent' => $sent !== null, 'email' => $sent['email'] ?? null];
        })(),
        'settle' => ['settled' => Order::query()->findOrFail((int) $arguments['order'])->resolveAttention(User::query()->findOrFail((int) $arguments['by']), (string) $arguments['note'])],
        'cancel' => ['closing' => app(CloseCheckout::class)->cancel(Order::query()->findOrFail((int) $arguments['order']), null)->name],
        'emails-paid' => (function () use ($arguments): array {
            app(SendOrderEmails::class)->paid(new OrderPaid((int) $arguments['order'], (int) $arguments['announcement']));

            return ['done' => true];
        })(),
        'put-back' => (function () use ($arguments): array {
            $order = Order::query()->findOrFail((int) $arguments['order']);

            return ['done' => app(PutBackOnSale::class)->item($order, $order->items()->firstOrFail(), User::query()->findOrFail((int) $arguments['by']))];
        })(),
        // Requests and quotes (work package 7).
        'quote-pay' => (function () use ($app, $arguments): array {
            $request = Request::create('/quote/'.$arguments['token'].'/pay', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.'.random_int(1, 250)]);
            $response = $app->make(HttpKernel::class)->handle($request);

            return ['http' => $response->getStatusCode(), 'to' => (string) ($response->headers->get('X-Inertia-Location') ?? $response->headers->get('Location'))];
        })(),
        'quote-send' => (function () use ($arguments): array {
            $sending = app(Quotes::class)->send(PieceRequest::query()->findOrFail((int) $arguments['request']), User::query()->findOrFail((int) $arguments['by']));

            return ['status' => $sending->status, 'quote' => $sending->quote?->id, 'email' => $sending->email];
        })(),
        'quote-withdraw' => ['withdrawal' => app(Quotes::class)->withdraw(Quote::query()->findOrFail((int) $arguments['quote']), User::query()->findOrFail((int) $arguments['by']))->name],
        // Any route, through the HTTP kernel, as a visitor or as someone
        // signed in to the studio (the review of Phase 5: L11, L13).
        'http' => (function () use ($app, $arguments): array {
            if (isset($arguments['as'])) {
                $app['auth']->guard('web')->setUser(User::query()->findOrFail((int) $arguments['as']));
            }

            $request = Request::create((string) $arguments['path'], (string) ($arguments['method'] ?? 'POST'), (array) ($arguments['data'] ?? []), [], [], ['REMOTE_ADDR' => '203.0.113.'.random_int(1, 250)]);
            $response = $app->make(HttpKernel::class)->handle($request);

            return ['http' => $response->getStatusCode(), 'to' => (string) ($response->headers->get('X-Inertia-Location') ?? $response->headers->get('Location'))];
        })(),
        'remove-details' => ['removed' => app(RemoveBuyerDetails::class)->from(Order::query()->findOrFail((int) $arguments['order']))],
        default => throw new InvalidArgumentException('No such action.'),
    };
} catch (Throwable $error) {
    $result = [
        'error' => $error::class,
        'code' => $error instanceof QueryException ? ($error->errorInfo[1] ?? null) : $error->getCode(),
        'message' => mb_substr($error->getMessage(), 0, 300),
    ];
}

$result['began'] = $began;
$result['took'] = round(microtime(true) - $began, 3);

echo json_encode($result, JSON_THROW_ON_ERROR);
