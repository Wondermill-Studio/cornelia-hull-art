<?php

namespace App\Http\Controllers\Studio;

use App\Actions\Studio\ManageSubjects;
use App\Http\Controllers\Controller;
use App\Models\Subject;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The gallery's subjects, managed inside Site settings (D-070). Each change
 * happens at once (there is no Save for them) and redirects back to the
 * screen. Nothing here deletes a subject for good (D-064).
 */
class SubjectController extends Controller
{
    public function __construct(private readonly ManageSubjects $subjects) {}

    public function store(Request $request): RedirectResponse
    {
        $name = $this->validName($request);

        $this->subjects->add($name);

        return back();
    }

    public function update(Request $request, Subject $subject): RedirectResponse
    {
        $name = $this->validName($request, $subject);

        $this->subjects->rename($subject, $name);

        return back();
    }

    public function move(Request $request, Subject $subject): RedirectResponse
    {
        /** @var array{direction: 'up'|'down'} $data */
        $data = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]]);

        $this->subjects->move($subject, $data['direction']);

        return back();
    }

    public function destroy(Subject $subject): RedirectResponse
    {
        $this->subjects->remove($subject);

        return back();
    }

    /**
     * Brings a removed subject back. One that is not removed is left alone.
     */
    public function restore(Subject $subject): RedirectResponse
    {
        $this->subjects->restore($subject);

        return back();
    }

    /**
     * The typed name, tidied, when it is acceptable: not empty, not too long
     * and not the name of another subject (a removed one included, which is
     * offered back instead through `restore`, the removed subject's id).
     *
     * @throws ValidationException
     */
    private function validName(Request $request, ?Subject $subject = null): string
    {
        $request->validate(
            ['name' => ['required', 'string', 'max:'.ManageSubjects::NAME_MAX]],
            [
                'name.required' => 'Type a name for the subject.',
                'name.max' => 'A subject\'s name can be up to :max characters.',
            ],
        );

        $name = ManageSubjects::tidy((string) $request->string('name'));

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Type a name for the subject.']);
        }

        $same = ManageSubjects::withName($name, $subject);

        if ($same !== null && ! $same->trashed()) {
            throw ValidationException::withMessages(['name' => "You already have a subject called “{$same->name}”."]);
        }

        if ($same !== null) {
            throw ValidationException::withMessages([
                'name' => "“{$same->name}” was removed earlier. You can bring it back instead.",
                'restore' => (string) $same->id,
            ]);
        }

        return $name;
    }
}
