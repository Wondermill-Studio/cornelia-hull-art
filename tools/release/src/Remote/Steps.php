<?php

declare(strict_types=1);

namespace Release\Remote;

use Closure;
use Release\Operation\Journal;
use Release\Operation\Recovery;
use Throwable;

/**
 * One operation's steps, each journalled before it starts and after it
 * ends (Release\Operation\Journal), and told to the operator as it goes.
 */
final class Steps
{
    /** @param Closure(string): void $say */
    public function __construct(private readonly Journal $journal, public readonly string $operation, private readonly Closure $say) {}

    /**
     * Refuses to start while the journal's last operation is unfinished:
     * recovery comes first.
     */
    public static function assertSettled(Journal $journal): void
    {
        try {
            $assessment = (new Recovery)->assess($journal->read());
        } catch (Throwable $error) {
            throw new Refused('The journal cannot be read ('.$error->getMessage().'): recover first.');
        }

        if (! in_array($assessment['verdict'], [Recovery::CLEAN, Recovery::NOTHING_CHANGED], true)) {
            throw new Refused('The last operation ('.$assessment['operation'].') is unfinished: '.$assessment['verdict'].'. '.$assessment['explanation'].' Run recover first.');
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  array<string, scalar|null>  $data
     * @return T
     */
    public function run(string $step, Closure $work, array $data = []): mixed
    {
        $this->journal->record($this->operation, $step, Journal::INTENT, $data);
        ($this->say)($step.'…');

        try {
            $result = $work();
        } catch (Throwable $error) {
            $this->journal->record($this->operation, $step, Journal::FAILED, ['error' => mb_substr($error->getMessage(), 0, 500)]);
            ($this->say)($step.' failed: '.$error->getMessage());

            throw $error;
        }

        $this->journal->record($this->operation, $step, Journal::DONE);

        return $result;
    }

    /** @param array<string, scalar|null> $data */
    public function mark(string $step, string $state, array $data = []): void
    {
        $this->journal->record($this->operation, $step, $state, $data);
    }
}
