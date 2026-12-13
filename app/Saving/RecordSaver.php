<?php

namespace App\Saving;

use App\Enums\ActivityAction;
use App\Models\Contracts\LockVersioned;
use App\Support\ActivityRecorder;
use App\Support\ReadCommittedTransaction;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator as ValidatorInstance;
use Throwable;

/**
 * The one save contract of the studio (D-082, plan section 7).
 *
 * A save is one request carrying the WHOLE intended state of a record:
 *
 *     PUT { "save_id": "<uuid>", "lock_version": 7, "values": { "title": "…", "intro": "…" } }
 *
 * `lock_version` is the version the editor's state is based on; `save_id`
 * is made by the editor for this save. The record is locked and everything
 * is applied in one transaction or not at all. That transaction reads the
 * latest committed data (App\Support\ReadCommittedTransaction): the queue
 * writes a piece's photographs while it makes their sizes, and a save that
 * had read them just before was refused by the database and lost (D-157).
 * Every answer is JSON with an
 * `outcome`, and the HTTP status tells them apart:
 *
 * | Status | outcome   | Meaning                                                                                          |
 * | ------ | --------- | ------------------------------------------------------------------------------------------------ |
 * | 200    | saved     | Stored. `record` is the stored state, as cleaned by the server, with the new `lock_version`        |
 * | 422    | invalid   | `errors` per field, in plain words. In a draft the valid fields were still saved: `saved_fields`   |
 * |        |           | and `unsaved_fields` say which. A record on the site is all or nothing: `saved_fields` is empty    |
 * | 409    | conflict  | The record moved on since `lock_version`. Nothing written. `record` is the current state          |
 * | 401    | signed_out| Not signed in (also when the session, and with it the form token, has expired). Nothing written   |
 * | 419    |           | Signed in, but the form token is stale: fetch a fresh one and send the same save again            |
 * | 403    |           | Not allowed. Nothing written                                                                     |
 * | 403    | other_user| Someone other than the person named in `X-Studio-User` is signed in now. Nothing read or written |
 *
 * The editor's save queue names the person it saves for in the
 * `X-Studio-User` header: whoever opened the editor. If someone else is
 * signed in to the browser by the time it is sent (she signed in again in
 * another tab, as someone else), the save is refused before anything is
 * read, so her words are never stored under another person's name; the
 * editor keeps them, in the tab and in her own recovery data, and asks her
 * to sign in as herself. Without the header nothing is checked.
 *
 * A save whose `save_id` is the record's `last_save_id` was applied before
 * (its answer was lost): it is not applied again and is answered as it was
 * the first time, with the current state. Only a save that changes something
 * writes, takes a new version and records its id.
 *
 * Publishing, unpublishing and the like are never a side effect of a save:
 * transition() runs them on their own, with the same version check.
 */
final class RecordSaver
{
    /** Whom the editor's save is for: the id of the person who opened it. */
    public const USER_HEADER = 'X-Studio-User';

    /**
     * @template TRecord of Model&LockVersioned
     *
     * @param  TRecord  $record
     * @param  RecordForm<TRecord>  $form
     */
    public function save(Request $request, Model $record, RecordForm $form): JsonResponse
    {
        if ($someoneElse = $this->forSomeoneElse($request)) {
            return $someoneElse;
        }

        $envelope = Validator::make($request->all(), [
            'save_id' => ['required', 'string', 'uuid'],
            'lock_version' => ['required', 'integer', 'min:0'],
            'values' => ['present', 'array'],
        ]);

        if ($envelope->fails()) {
            return $this->respond(422, 'invalid', $record, $form, [
                'message' => 'The save could not be read.',
                'errors' => $envelope->errors()->toArray(),
                'saved_fields' => [],
                'unsaved_fields' => $form->fields(),
            ]);
        }

        $saveId = Str::lower($request->string('save_id')->toString());
        $lockVersion = $request->integer('lock_version');
        /** @var array<string, mixed> $sent */
        $sent = (array) $request->input('values');
        $values = Arr::only($sent, $form->fields());

        /** @var array{0: int, 1: string, 2: array<string, mixed>, 3: TRecord, 4: bool} $result */
        $result = ReadCommittedTransaction::run(function () use ($record, $form, $saveId, $lockVersion, $values): array {
            $fresh = $this->lock($record);

            $level = $form->levelFor($fresh);
            $validator = $this->validator($form, $fresh, $level, $values);
            $invalid = $this->invalidFields($validator);

            // Applied before; the editor did not hear the answer. Answer
            // the same way again, without applying anything.
            if ($fresh->getAttribute('last_save_id') === $saveId) {
                return $this->outcome($form, $fresh, $validator, $invalid, $level, replayed: true, changed: false);
            }

            if ((int) $fresh->getAttribute('lock_version') !== $lockVersion) {
                return [409, 'conflict', [
                    'message' => 'This was changed somewhere else.',
                ], $fresh, false];
            }

            if ($invalid !== [] && $level === ValidationLevel::Publish) {
                return $this->outcome($form, $fresh, $validator, $invalid, $level, replayed: false, changed: false);
            }

            $related = $form->apply($fresh, Arr::except($values, $invalid));
            $changed = $related || $fresh->isDirty();

            if ($changed) {
                $fresh->forceFill(['last_save_id' => $saveId]);
                $fresh->saveIfVersion($lockVersion);
            }

            return $this->outcome($form, $fresh, $validator, $invalid, $level, replayed: false, changed: $changed);
        });

        [$status, $outcome, $extra, $fresh, $changed] = $result;

        if ($changed) {
            $this->afterCommit($form, $fresh);
        }

        return $this->respond($status, $outcome, $fresh, $form, $extra);
    }

    /**
     * A change of state with its own button (put on the site, take off the
     * site…), never a side effect of a save. The request carries
     * `lock_version` and, from the editor, a `save_id` of its own; the change
     * applies to the SAVED state, which must pass $requires (publish level
     * for publishing) first. The editor empties its save queue before asking.
     *
     * Like a save, a change sent again with the same `save_id` after its
     * answer was lost is answered as done, not refused because the version
     * it moved on is no longer the one it names, and not made twice.
     *
     * @template TRecord of Model&LockVersioned
     *
     * @param  TRecord  $record
     * @param  RecordForm<TRecord>  $form
     * @param  Closure(TRecord, int): mixed  $change  Makes the change, guarded by the version it is given.
     */
    public function transition(
        Request $request,
        Model $record,
        RecordForm $form,
        Closure $change,
        ?ValidationLevel $requires = null,
        ?ActivityAction $action = null,
        string $refusal = 'This cannot be done yet.',
    ): JsonResponse {
        if ($someoneElse = $this->forSomeoneElse($request)) {
            return $someoneElse;
        }

        $envelope = Validator::make($request->all(), [
            'lock_version' => ['required', 'integer', 'min:0'],
            'save_id' => ['nullable', 'string', 'uuid'],
        ]);

        if ($envelope->fails()) {
            return $this->respond(422, 'invalid', $record, $form, [
                'message' => 'The request could not be read.',
                'errors' => $envelope->errors()->toArray(),
            ]);
        }

        $lockVersion = $request->integer('lock_version');
        $saveId = $request->filled('save_id') ? Str::lower($request->string('save_id')->toString()) : null;

        /** @var array{0: int, 1: string, 2: array<string, mixed>, 3: TRecord} $result */
        $result = ReadCommittedTransaction::run(function () use ($record, $form, $change, $requires, $action, $refusal, $lockVersion, $saveId): array {
            $fresh = $this->lock($record);

            // Done before; the editor did not hear the answer.
            if ($saveId !== null && $fresh->getAttribute('last_save_id') === $saveId) {
                return [200, 'saved', ['replayed' => true], $fresh];
            }

            if ((int) $fresh->getAttribute('lock_version') !== $lockVersion) {
                return [409, 'conflict', ['message' => 'This was changed somewhere else.'], $fresh];
            }

            if ($requires !== null) {
                $validator = $this->validator($form, $fresh, $requires, $form->values($fresh));

                if ($validator->fails()) {
                    return [422, 'invalid', [
                        'message' => $refusal,
                        'errors' => $this->errors($validator),
                    ], $fresh];
                }
            }

            $change($fresh, $lockVersion);

            // Asking for what is already so changes nothing and logs nothing.
            if ($action !== null && $fresh->wasChanged()) {
                ActivityRecorder::record($action, $fresh, $this->label($fresh));
            }

            // A change that moved the version on remembers who asked for it,
            // so the same request sent again is known (a direct update: the
            // version is not moved again).
            if ($saveId !== null && (int) $fresh->newQuery()->whereKey($fresh->getKey())->value('lock_version') !== $lockVersion) {
                $fresh->newQuery()->whereKey($fresh->getKey())->update(['last_save_id' => $saveId]);
                $fresh->setAttribute('last_save_id', $saveId);
                $fresh->syncOriginalAttribute('last_save_id');
            }

            return [200, 'saved', [], $fresh];
        });

        [$status, $outcome, $extra, $fresh] = $result;

        if ($status === 200 && ! isset($extra['replayed'])) {
            $this->afterCommit($form, $fresh);
        }

        return $this->respond($status, $outcome, $fresh, $form, $extra);
    }

    /**
     * The form's work once the change is committed (the public copies of
     * photographs brought into line). The change is stored whatever happens
     * there: a failure (a disk that cannot be written) is reported, and the
     * answer still says it was saved, which it was. photos:reconcile, every
     * hour, brings the public copies into line again.
     *
     * @template TRecord of Model&LockVersioned
     *
     * @param  RecordForm<TRecord>  $form
     * @param  TRecord  $record
     */
    private function afterCommit(RecordForm $form, Model $record): void
    {
        try {
            $form->afterCommit($record);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The stored state as the editor receives it, on the edit screen and in
     * every answer: `lock_version`, `values` and the form's meta (`status`…).
     *
     * @template TRecord of Model&LockVersioned
     *
     * @param  TRecord  $record
     * @param  RecordForm<TRecord>  $form
     * @return array<string, mixed>
     */
    public function state(Model $record, RecordForm $form): array
    {
        return [
            'lock_version' => (int) $record->getAttribute('lock_version'),
            'values' => $form->values($record),
            ...$form->meta($record),
        ];
    }

    /**
     * The record again, locked until the transaction ends.
     *
     * @template TRecord of Model&LockVersioned
     *
     * @param  TRecord  $record
     * @return TRecord
     */
    private function lock(Model $record): Model
    {
        /** @var TRecord $fresh */
        $fresh = $record->newQuery()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

        return $fresh;
    }

    /**
     * @template TRecord of Model&LockVersioned
     *
     * @param  TRecord  $record
     * @param  RecordForm<TRecord>  $form
     * @param  array<string, mixed>  $values
     */
    private function validator(RecordForm $form, Model $record, ValidationLevel $level, array $values): ValidatorInstance
    {
        $rules = $form->rules($record, $level);

        // The whole intended state: every field is sent, even if empty.
        foreach ($form->fields() as $field) {
            $rule = $rules[$field] ?? [];
            $rules[$field] = ['present', ...match (true) {
                is_string($rule) => explode('|', $rule),
                is_array($rule) => array_values($rule),
                default => [$rule],
            }];
        }

        /** @var ValidatorInstance $validator */
        $validator = Validator::make($values, $rules, [
            'present' => 'This was missing from the save.',
            ...$form->messages(),
        ], $form->attributes());

        return $validator;
    }

    /**
     * The top-level fields with an error anywhere inside them.
     *
     * @return list<string>
     */
    private function invalidFields(ValidatorInstance $validator): array
    {
        if (! $validator->fails()) {
            return [];
        }

        return array_values(array_unique(array_map(
            fn (string $key): string => Str::before($key, '.'),
            array_keys($validator->errors()->toArray()),
        )));
    }

    /**
     * @return array<string, list<string>>
     */
    private function errors(ValidatorInstance $validator): array
    {
        /** @var array<string, list<string>> $errors */
        $errors = $validator->errors()->toArray();

        return $errors;
    }

    /**
     * @template TRecord of Model&LockVersioned
     *
     * @param  RecordForm<TRecord>  $form
     * @param  TRecord  $record
     * @param  list<string>  $invalid
     * @return array{0: int, 1: string, 2: array<string, mixed>, 3: TRecord, 4: bool}
     */
    private function outcome(
        RecordForm $form,
        Model $record,
        ValidatorInstance $validator,
        array $invalid,
        ValidationLevel $level,
        bool $replayed,
        bool $changed,
    ): array {
        $extra = $replayed ? ['replayed' => true] : [];

        if ($invalid === []) {
            return [200, 'saved', $extra, $record, $changed];
        }

        $saved = $level === ValidationLevel::Draft
            ? array_values(array_diff($form->fields(), $invalid))
            : [];

        return [422, 'invalid', [
            ...$extra,
            'message' => $saved === []
                ? 'Nothing was saved. Check the highlighted fields.'
                : 'Some of this was saved. Check the highlighted fields.',
            'errors' => $this->errors($validator),
            'saved_fields' => $saved,
            'unsaved_fields' => array_values(array_diff($form->fields(), $saved)),
        ], $record, $changed];
    }

    /**
     * @template TRecord of Model&LockVersioned
     *
     * @param  TRecord  $record
     * @param  RecordForm<TRecord>  $form
     * @param  array<string, mixed>  $extra
     */
    private function respond(int $status, string $outcome, Model $record, RecordForm $form, array $extra): JsonResponse
    {
        return new JsonResponse([
            'outcome' => $outcome,
            ...$extra,
            'record' => $this->state($record, $form),
        ], $status);
    }

    /**
     * The refusal of a save or change meant for someone other than the
     * person signed in now (`X-Studio-User`), or null to go on.
     */
    private function forSomeoneElse(Request $request): ?JsonResponse
    {
        $for = $request->header(self::USER_HEADER);

        if ($for === null || $for === (string) $request->user()?->getAuthIdentifier()) {
            return null;
        }

        return new JsonResponse([
            'outcome' => 'other_user',
            'message' => 'Someone else is signed in now.',
        ], 403);
    }

    private function label(Model $record): string
    {
        $title = $record->getAttribute('title');

        return is_string($title) && $title !== '' ? $title : 'Untitled';
    }
}
