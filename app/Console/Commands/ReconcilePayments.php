<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Shop\Checkout\Reconcile;
use App\Shop\OwedEmails;
use App\Shop\Requests\Quotes;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Settles what a request or a message from the payment gateway should
 * have settled and did not (App\Shop\Checkout\Reconcile; plan section 6).
 * Scheduled each minute; safe to run at any time, any number of times,
 * and at the same moment as itself.
 *
 * The same run settles quotes (App\Shop\Requests\Quotes::sweep()) and
 * sends the emails that are owed (App\Shop\OwedEmails).
 *
 * It never gives up what an order holds because the gateway could not be
 * asked: it says so here, and tries again on the next run.
 *
 * Fails (exit code 1) when something could not be settled this time, and
 * says what in its output and in the log. Orders are named by their
 * numbers only; nothing printed or logged is a buyer's.
 */
#[Signature('shop:reconcile {--order= : Check one order only, by its number}')]
#[Description('Check payments with the payment gateway: apply stored messages, recover and close payment pages')]
class ReconcilePayments extends Command
{
    public function handle(Reconcile $reconcile, Quotes $quotes, OwedEmails $emails): int
    {
        $number = $this->option('order');

        if (is_string($number) && $number !== '') {
            $order = Order::query()->where('number', $number)->first();

            if ($order === null) {
                $this->error('There is no order with that number.');

                return self::FAILURE;
            }

            $report = $reconcile->order($order);
        } else {
            $report = $reconcile->run();

            // Quotes (plan section 9): withdrawals that could not be
            // finished when they were asked for, and quotes past their
            // date. After the payments, so that a page closed just now
            // is seen as closed.
            $swept = $quotes->sweep();

            if (array_sum($swept) > 0) {
                $this->line(sprintf('Quotes: %d withdrawn, %d still being withdrawn, %d ran out.', $swept['withdrawn'], $swept['waiting'], $swept['ranOut']));
            }

            // Emails the studio's own actions owe and that never went
            // (a decline, a withdrawal, an invitation, a cancellation).
            $owed = $emails->send();

            if ($owed > 0) {
                $this->line(sprintf('Emails that were owed: %d.', $owed));
            }
        }

        $this->line($report->summary());

        foreach ($report->unsettled as $line) {
            $this->line('  '.OutputFormatter::escape($line));
        }

        // The scheduler throws this command's output away, so what could
        // not be settled is also said in the log: one entry for the run.
        if (! $report->isClean()) {
            Log::warning($report->summary(), ['unsettled' => array_slice($report->unsettled, 0, 20)]);
        }

        return $report->isClean() ? self::SUCCESS : self::FAILURE;
    }
}
