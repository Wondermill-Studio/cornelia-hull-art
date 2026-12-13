<?php

namespace App\Saving;

use App\Models\Contracts\LockVersioned;
use Illuminate\Database\Eloquent\Model;

/**
 * What one kind of record contributes to the save contract (D-082): its
 * fields, its validation at both levels, how the editor's values are written
 * to it and how its stored state is read back. App\Saving\RecordSaver does
 * the rest (the envelope, the version check, the transaction, idempotency,
 * the responses), the same way for every kind of record.
 *
 * A "field" is a top-level key of the envelope's `values`. In a draft each
 * field is saved or refused as a whole: a field may be a list (the ordered
 * photos of a piece, its print options) whose rules are written with nested
 * keys such as `photos.*.alt_text`; an error anywhere inside it refuses that
 * whole field and nothing else.
 *
 * @template TRecord of Model&LockVersioned
 */
abstract class RecordForm
{
    /**
     * The top-level keys of `values`, in the order the editor shows them.
     *
     * @return list<string>
     */
    abstract public function fields(): array;

    /**
     * Validation rules keyed by field (nested keys allowed), without the
     * `values.` prefix. Draft: types and lengths only. Publish: also
     * everything the record needs to be on the site.
     *
     * @param  TRecord  $record
     * @return array<string, mixed>
     */
    abstract public function rules(Model $record, ValidationLevel $level): array;

    /**
     * Whether saves of this record are checked as a draft (each field saved
     * on its own if valid) or at publish level (all or nothing). A record on
     * the site must never be saved into a state it could not be published in.
     *
     * @param  TRecord  $record
     */
    abstract public function levelFor(Model $record): ValidationLevel;

    /**
     * Writes the given, already validated, fields onto the record and any
     * rows that belong to it. Runs inside the save's transaction with the
     * record locked. Must not save the record itself: the saver does that,
     * with the version check, when something changed.
     *
     * @param  TRecord  $record
     * @param  array<string, mixed>  $values  Only the fields being saved.
     * @return bool Whether rows other than the record itself changed.
     */
    abstract public function apply(Model $record, array $values): bool;

    /**
     * The stored state as the editor shows it, keyed by field.
     *
     * @param  TRecord  $record
     * @return array<string, mixed>
     */
    abstract public function values(Model $record): array;

    /**
     * Where the record stands, for the editor: at least `status`.
     *
     * @param  TRecord  $record
     * @return array<string, mixed>
     */
    abstract public function meta(Model $record): array;

    /**
     * Validation messages in her words, keyed as Laravel expects
     * (`title.required`), without the `values.` prefix.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [];
    }

    /**
     * Names of fields as she knows them, for messages that use :attribute.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [];
    }

    /**
     * Runs after a save that changed something has been committed, e.g. to
     * publish or withdraw public photo copies to match (work package 7).
     *
     * @param  TRecord  $record
     */
    public function afterCommit(Model $record): void {}
}
