<?php

namespace App\Shop\Checkout;

/**
 * What a reconciliation run did, and what it could not settle, in plain
 * lines. Orders are named by their numbers; nothing here is a buyer's.
 */
final class ReconcileReport
{
    public int $messagesApplied = 0;

    public int $recovered = 0;

    public int $paid = 0;

    public int $closed = 0;

    public int $refunded = 0;

    /** The run stopped taking up new work: it had run long enough, or asked the gateway often enough. The rest waits for the next run. */
    public bool $stoppedEarly = false;

    /** @var list<string> What could not be settled this time. Nothing was done about these. */
    public array $unsettled = [];

    public function isClean(): bool
    {
        return $this->unsettled === [];
    }

    public function summary(): string
    {
        return sprintf(
            'Payments checked: %d stored message(s) applied, %d payment page(s) recovered, %d order(s) found paid, %d closed unpaid, %d not settled.',
            $this->messagesApplied, $this->recovered, $this->paid, $this->closed, count($this->unsettled),
        ).($this->refunded > 0 ? ' '.$this->refunded.' refund(s) or dispute(s) found.' : '')
            .($this->stoppedEarly ? ' Stopped early; the rest is left to the next run.' : '');
    }
}
