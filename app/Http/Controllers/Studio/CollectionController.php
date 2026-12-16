<?php

namespace App\Http\Controllers\Studio;

use App\Actions\Studio\ManageCollections;
use App\Actions\Studio\ManageSubjects;
use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The gallery's collections, managed inside Site settings beside the
 * subjects and in the same way (SubjectController). Each change happens at
 * once (there is no Save for them) and redirects back to the screen. Nothing
 * here deletes a collection for good (D-064): a removed one keeps its
 * pieces and can be brought back.
 */
class CollectionController extends Controller
{
    public function __construct(private readonly ManageCollections $collections) {}

    public function store(Request $request): RedirectResponse
    {
        [$name, $singular] = $this->validNames($request);

        $this->collections->add($name, $singular);

        return back();
    }

    public function update(Request $request, Category $collection): RedirectResponse
    {
        [$name, $singular] = $this->validNames($request, $collection);

        $this->collections->rename($collection, $name, $singular);

        return back();
    }

    public function move(Request $request, Category $collection): RedirectResponse
    {
        /** @var array{direction: 'up'|'down'} $data */
        $data = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]]);

        $this->collections->move($collection, $data['direction']);

        return back();
    }

    /** "Show on home page", for one collection. */
    public function homePage(Request $request, Category $collection): RedirectResponse
    {
        $request->validate(['shown' => ['required', 'boolean']]);

        $this->collections->showOnHomePage($collection, $request->boolean('shown'));

        return back();
    }

    /** The piece that stands for it there; none leaves it to its first piece. */
    public function cover(Request $request, Category $collection): RedirectResponse
    {
        $request->validate(['artwork' => ['present', 'nullable', 'integer']]);

        $this->collections->chooseCover($collection, $request->input('artwork') === null ? null : $request->integer('artwork'));

        return back();
    }

    public function destroy(Category $collection): RedirectResponse
    {
        $this->collections->remove($collection);

        return back();
    }

    /**
     * Brings a removed collection back. One that is not removed is left alone.
     */
    public function restore(Category $collection): RedirectResponse
    {
        $this->collections->restore($collection);

        return back();
    }

    /**
     * The typed name and word for one piece, tidied, when they are
     * acceptable: the name not empty, neither too long, and the name not
     * that of another collection (a removed one included, which is offered
     * back instead through `restore`, the removed collection's id). The
     * word for one piece may be left empty: the name is used.
     *
     * @return array{string, string}
     *
     * @throws ValidationException
     */
    private function validNames(Request $request, ?Category $collection = null): array
    {
        $request->validate(
            [
                'name' => ['required', 'string', 'max:'.ManageCollections::NAME_MAX],
                'singular' => ['nullable', 'string', 'max:'.ManageCollections::NAME_MAX],
            ],
            [
                'name.required' => 'Type a name for the collection.',
                'name.max' => 'A collection\'s name can be up to :max characters.',
                'singular.max' => 'What one piece is called can be up to :max characters.',
            ],
        );

        $name = ManageSubjects::tidy((string) $request->string('name'));

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Type a name for the collection.']);
        }

        $same = ManageCollections::withName($name, $collection);

        if ($same !== null && ! $same->trashed()) {
            throw ValidationException::withMessages(['name' => "You already have a collection called “{$same->name}”."]);
        }

        if ($same !== null) {
            throw ValidationException::withMessages([
                'name' => "“{$same->name}” was removed earlier. You can bring it back instead.",
                'restore' => (string) $same->id,
            ]);
        }

        return [$name, ManageSubjects::tidy((string) $request->string('singular'))];
    }
}
