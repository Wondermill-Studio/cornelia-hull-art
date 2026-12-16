<?php

namespace App\Testing;

use App\Demo\SampleArtwork;
use App\Demo\SampleSeries;
use App\Enums\ActivityAction;
use App\Enums\Availability;
use App\Enums\ListingStatus;
use App\Enums\PageStatus;
use App\Enums\SeriesOrderMode;
use App\Enums\SettingKey;
use App\Enums\UserRole;
use App\Models\Artwork;
use App\Models\ArtworkThumbnail;
use App\Models\Category;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\Series;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Photos\PhotoPublisher;
use App\Security\SetUpLinks;
use App\Security\TrustedDevices;
use App\Support\ActivityRecorder;
use App\Support\SiteSettings;
use App\Support\StudioRoles;
use Database\Seeders\BrowserTestingSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;

/**
 * Lets a browser test make the records it needs under names of its own, and
 * read what is stored, in the isolated browser-testing instance and nowhere
 * else (docs/browser-testing.md: "each test creates what it needs").
 *
 * The routes exist only when the application is that instance
 * (BrowserTestingServiceProvider, after BrowserTestingInstance has checked
 * that its databases and storage are its own). All but two carry no
 * session, so they sign no one in and change nothing about anyone's
 * account; copySession() works only on a session already signed in, and
 * holdSession() only reads and writes back the caller's own.
 */
final class BrowserFixturesController
{
    public static function routes(): void
    {
        Route::prefix('e2e/fixtures')->group(function () {
            Route::post('pages', [self::class, 'createPage']);
            Route::get('pages/{id}', [self::class, 'showPage'])->whereNumber('id');
            Route::patch('pages/{id}', [self::class, 'changePage'])->whereNumber('id');
            Route::post('artwork', [self::class, 'createArtwork']);
            // The sample pieces of demo:artwork, for the public pages' tests.
            Route::post('demo-artwork', [self::class, 'loadDemoArtwork']);
            Route::get('artwork/{id}', [self::class, 'showArtwork'])->whereNumber('id');
            // A collection of a test's own, with pieces (collection-covers.spec.ts).
            Route::post('collections', [self::class, 'createCollection']);
            Route::delete('collections/{id}', [self::class, 'removeCollection'])->whereNumber('id');
            Route::delete('settings', [self::class, 'resetSettings']);
            // The shop (tests/Browser/shop-support.ts).
            Route::put('shop', [self::class, 'setShop']);
            Route::post('shop/pieces', [self::class, 'createShopPiece']);
            Route::patch('shop/pieces/{id}', [self::class, 'changeShopPiece'])->whereNumber('id');
            Route::post('shop/series', [self::class, 'createShopSeries']);
            Route::patch('shop/series/{id}', [self::class, 'changeShopSeries'])->whereNumber('id');
            Route::post('contact', [self::class, 'openContact']);
            Route::post('activity', [self::class, 'addActivity']);
            Route::post('people', [self::class, 'createPerson']);
            Route::get('people/{id}/trusted-devices', [self::class, 'trustedDevices'])->whereNumber('id');
            // The one fixture route with a session (and so with its CSRF
            // check): it works on the caller's own session.
            Route::post('session/copy', [self::class, 'copySession'])->middleware('web');
            // A slow request in the caller's own session, for the test of
            // two requests at once (session-turns.spec.ts).
            Route::get('session/hold', [self::class, 'holdSession'])->middleware('web');
        });
    }

    /**
     * Gives the browser that asks a copy of its own signed-in session under a
     * new id, and leaves the original as it was.
     *
     * global-setup.ts signs in once per fixture account through the real
     * form, and every test starts from that saved session. Tests run in
     * parallel, and Laravel writes a session whole at the end of each
     * request, so two tests in one session lose each other's flashed data:
     * a validation error flashed for one test was read, or overwritten, by
     * another test's request, and the page took the save as a success
     * (site-settings.spec.ts). With a copy each, no test shares a session.
     *
     * Signs no one in: without a signed-in session it refuses, so it only
     * copies a sign-in the caller already has, and needs the session's own
     * CSRF token like any other form.
     */
    public function copySession(Request $request): Response
    {
        abort_unless(Auth::guard('web')->check(), 403);

        // A new id for the same data, without destroying the original; it
        // is saved under the new id when this request ends.
        $request->session()->migrate(false);

        return response()->noContent();
    }

    /**
     * Takes up to three seconds in the caller's session, then answers: what
     * any slow request does, such as another tab's page or the editor's
     * autosave on a slow connection. A browser test starts it, sends a form
     * in the same session while it runs, and sees whether the form's answer
     * survives it. Changes nothing in the session itself.
     */
    public function holdSession(Request $request): JsonResponse
    {
        usleep(1000 * min(3000, max(0, $request->integer('ms'))));

        return response()->json(['held' => true]);
    }

    /** What a page put on the site through a fixture says, unless told otherwise. */
    public const PUBLISHED_BODY = '<p>Words on the page.</p>';

    /**
     * A page with the given title, introduction and main text, on the site
     * if asked. A page on the site gets a main text if none is given, as it
     * could not have been put there without one.
     */
    public function createPage(Request $request): JsonResponse
    {
        $publish = $request->input('status') === PageStatus::Published->value;

        $page = Page::query()->create([
            'title' => $request->string('title', 'Browser test page')->toString(),
            'intro' => $request->input('intro'),
            'body' => $request->input('body', $publish ? self::PUBLISHED_BODY : null),
            'meta_description' => $request->input('meta_description'),
        ]);

        if ($publish) {
            $page->publish();
        }

        return $this->row($page->id, 201);
    }

    /**
     * The page's row exactly as stored, to compare before and after.
     */
    public function showPage(int $id): JsonResponse
    {
        return $this->row($id);
    }

    /**
     * Changes a page as someone else would, somewhere else.
     */
    public function changePage(Request $request, int $id): JsonResponse
    {
        $page = Page::query()->findOrFail($id);
        $page->fill($request->only(['title', 'intro', 'body', 'meta_description']))->save();

        return $this->row($id);
    }

    /**
     * A piece with the given title, in the first collection, as a draft or
     * on the site. One made on the site has no photographs: Artwork::publish()
     * does not ask, and a test adds them through the editor.
     */
    public function createArtwork(Request $request): JsonResponse
    {
        $artwork = Artwork::query()->create([
            'title' => $request->string('title', 'Browser test piece')->toString(),
            'category_id' => Category::query()->orderBy('sort_order')->orderBy('id')->value('id'),
            'is_featured' => $request->boolean('featured'),
        ]);

        if ($request->input('status') === ListingStatus::Published->value) {
            $artwork->publish();
        }

        return $this->showArtwork($artwork->id, 201);
    }

    /**
     * The piece's row as stored (without the private note), its
     * photographs, removed ones included, each with the address its small
     * size has, or would have, on the public site, and its prints.
     */
    public function showArtwork(int $id, int $status = 200): JsonResponse
    {
        $row = DB::table('artworks')->where('id', $id)->first();

        abort_if($row === null, 404);

        $photos = $this->photosOf('artwork_id', $id);

        return new JsonResponse([
            ...collect((array) $row)->except('private_note')->all(),
            'photos' => $photos,
            'thumbnail' => $this->thumbnailOf($id),
            'prints' => DB::table('print_options')->where('artwork_id', $id)->orderBy('sort_order')
                ->get(['id', 'label', 'price_cents', 'stock', 'sort_order'])->all(),
        ], $status);
    }

    /**
     * Makes (or restores) the sample pieces of `demo:artwork`, through the
     * real storage and conversion code, and lists every sample as stored:
     * its state, its address and each photograph with the pixel size of its
     * largest size, for the public pages' browser tests to check against.
     * Making them takes the best part of a minute the first time; again,
     * it only checks they are as they should be.
     */
    public function loadDemoArtwork(Request $request): JsonResponse
    {
        $lock = Cache::lock('e2e-demo-artwork', 600);

        $lock->block(300, fn () => app(SampleArtwork::class)->load(max(1, min(200, $request->integer('count', SampleArtwork::DEFINED)))));

        $pieces = Artwork::withTrashed()->where('source_ref', 'like', SampleArtwork::MARK.'%')->orderBy('source_ref')->get()
            ->map(fn (Artwork $piece) => [
                'title' => $piece->title,
                'slug' => $piece->slug,
                'status' => $piece->status->value,
                'trashed' => $piece->trashed(),
                'featured' => $piece->is_featured,
                'photos' => Photograph::withTrashed()->where('artwork_id', $piece->id)->orderBy('position')->orderBy('id')->get()
                    ->map(fn (Photograph $photo) => [
                        'label' => $photo->label,
                        'caption' => $photo->caption,
                        'state' => $photo->state->value,
                        'removed' => $photo->trashed(),
                        'largest' => collect((array) $photo->sizes)->sortByDesc('width')->first(),
                    ])->values()->all(),
            ])->values()->all();

        return new JsonResponse(['pieces' => $pieces]);
    }

    /**
     * A collection with pieces on the site, each with two real photographs,
     * in the order of their titles as given, behind every other piece in
     * the gallery. It is left off the home page,
     * which the public pages' tests are looking at meanwhile, until its
     * test shows it there.
     */
    public function createCollection(Request $request): JsonResponse
    {
        $name = $request->string('name')->toString();
        $collection = Category::query()->create(['name' => $name, 'singular' => $name, 'sort_order' => 900]);
        $collection->forceFill(['on_home_page' => false])->save();
        $pieces = [];

        foreach (array_values($request->array('pieces')) as $at => $title) {
            $piece = app(SampleArtwork::class)->extra('e2e-collection:'.Str::uuid(), [
                'title' => (string) $title,
                'collection' => 'stones',
                'availability' => Availability::NotForSale,
                'photos' => [[null, 900, 1200], [null, 1200, 900]],
            ]);
            DB::table('artworks')->where('id', $piece->id)->update([
                'category_id' => $collection->id,
                'published_at' => now()->subYears(20)->subDays($at),
            ]);
            $pieces[] = ['id' => $piece->id, 'title' => $piece->title, 'slug' => $piece->slug];
        }

        return new JsonResponse(['id' => $collection->id, 'name' => $collection->name, 'pieces' => $pieces], 201);
    }

    /**
     * Removes such a collection when its test is done. Its pieces stay on
     * the site, in none that shows: taken off it, their pictures would be
     * gone from under another test's page.
     */
    public function removeCollection(int $id): Response
    {
        Category::query()->whereKey($id)->delete();

        return response()->noContent();
    }

    /**
     * Puts every site setting back to what it is before anyone has saved
     * one: the registry's default theme, the theme's own headline, no words
     * and no contact email. A test that saves settings (they are shared by
     * every test, so only one at a time; see tests/Browser/settings-lock.ts)
     * calls this when it is done.
     */
    public function resetSettings(): Response
    {
        DB::table('settings')->delete();

        return response()->noContent();
    }

    /**
     * Turns the shop on or off and sets the flat shipping rate, as Site
     * settings would store them. The shop changes every public page (the
     * cart link, the prices), so the tests of the shop run after all the
     * others (playwright.config.ts) and turn it off when they are done.
     * "Take commission requests" goes on and off with it: it adds
     * "Commissions" to every page's menu.
     */
    public function setShop(Request $request): JsonResponse
    {
        app(SiteSettings::class)->setMany([
            SettingKey::ShopEnabled->value => $request->boolean('enabled'),
            SettingKey::ShippingFlatCents->value => max(0, $request->integer('shipping', 1500)),
            SettingKey::CommissionsEnabled->value => $request->boolean('enabled'),
        ]);

        return new JsonResponse(['enabled' => (new SiteSettings)->shopEnabled(), 'shipping' => (new SiteSettings)->shippingFlatCents()]);
    }

    /**
     * A piece on the site, for sale at a set price, with a real photograph
     * and any prints asked for ([label, cents, stock or null]). Not one of
     * the samples: each test of the shop buys its own.
     */
    public function createShopPiece(Request $request): JsonResponse
    {
        $prints = collect($request->array('prints'))
            ->map(fn ($print) => [(string) ($print['label'] ?? 'A4 print'), (int) ($print['price'] ?? 4500), isset($print['stock']) ? (int) $print['stock'] : null])
            ->values()->all();

        $piece = app(SampleArtwork::class)->extra('e2e-shop:'.Str::uuid(), [
            'title' => $request->string('title', 'Shop test piece')->toString(),
            'collection' => 'stones',
            // "sold" or "not_for_sale" for a piece whose original cannot be bought.
            'availability' => Availability::tryFrom($request->string('availability')->toString()) ?? Availability::Available,
            'price' => max(1, $request->integer('price', 12000)),
            'prints' => $prints,
            'photos' => [[null, 900, 1200]],
        ]);

        return $this->showArtwork($piece->id, 201);
    }

    /** Changes the price of a piece, or of its print with the given label, as the studio would between two views of a cart. */
    public function changeShopPiece(Request $request, int $id): JsonResponse
    {
        if ($request->filled('print')) {
            DB::table('print_options')->where('artwork_id', $id)->where('label', $request->string('print')->toString())
                ->update(['price_cents' => max(1, $request->integer('price'))]);
        } else {
            DB::table('artworks')->where('id', $id)->update(['price_cents' => max(1, $request->integer('price'))]);
        }

        return $this->showArtwork($id);
    }

    /**
     * A made-to-order series on the site, with real photographs. Styles:
     * [label, what it adds in cents]; photos: [label, the styles it
     * shows, and a caption if the test gives one: the label is never shown
     * on the site (D-241)]. `direct` false makes one that is asked for first. Not one
     * of `demo:series`' samples: each test of the shop makes its own.
     */
    public function createShopSeries(Request $request): JsonResponse
    {
        $series = app(SampleSeries::class)->extra('e2e-shop:'.Str::uuid(), [
            'title' => $request->string('title', 'Shop test series')->toString(),
            'summary' => 'A series made for a browser test.',
            'description' => '<p>Made for a browser test.</p>',
            'mode' => $request->boolean('direct', true) ? SeriesOrderMode::Direct : SeriesOrderMode::ApprovedFirst,
            'price' => max(1, $request->integer('price', 8500)),
            'lead_time' => $request->string('lead_time', 'About three weeks')->toString(),
            'notes' => $request->boolean('notes', true),
            'styles' => collect($request->array('styles'))
                ->map(fn ($style) => [(string) ($style['label'] ?? 'Style'), (int) ($style['adds'] ?? 0)])->values()->all(),
            'photos' => collect($request->array('photos'))
                ->map(fn ($photo, $at) => [(string) ($photo['label'] ?? 'View'), $at % 2 === 0 ? 900 : 1200, $at % 2 === 0 ? 1200 : 800, array_values(array_map(strval(...), (array) ($photo['shows'] ?? []))), isset($photo['caption']) ? (string) $photo['caption'] : null])
                ->values()->all() ?: [['Front', 900, 1200, []]],
        ]);

        return $this->showSeries($series->id, 201);
    }

    /** Changes the price of a series, as the studio would between two views of a cart. */
    public function changeShopSeries(Request $request, int $id): JsonResponse
    {
        DB::table('series')->where('id', $id)->update(['base_price_cents' => max(1, $request->integer('price'))]);

        return $this->showSeries($id);
    }

    private function showSeries(int $id, int $status = 200): JsonResponse
    {
        $series = Series::query()->findOrFail($id);

        return new JsonResponse([
            'id' => $series->id,
            'title' => $series->title,
            'slug' => $series->slug,
            'price_cents' => $series->base_price_cents,
            'styles' => $series->styles()->get()->map(fn ($style) => ['label' => $style->label, 'adds_cents' => $style->price_adjustment_cents])->all(),
        ], $status);
    }

    /**
     * Puts the Contact page on the site, with words, if it is not there
     * yet (asking again changes nothing), so that the public form exists.
     * With `email`, also sets the address the studio is told at: a site
     * setting, so only for a test that holds the settings lock
     * (tests/Browser/settings-lock.ts), which empties the settings after.
     */
    public function openContact(Request $request): JsonResponse
    {
        $contact = Page::query()->where('slug', 'contact')->firstOrFail();

        if (! $contact->isOnSite()) {
            $contact->forceFill(['body' => $contact->body ?? '<p>Write to me about a piece, or anything else.</p>'])->save();
            $contact->publish();
        }

        if ($request->has('email')) {
            app(SiteSettings::class)->set(SettingKey::ContactEmail, $request->string('email')->toString());
        }

        return response()->json(['published' => true]);
    }

    /**
     * Writes lines in the activity log as the system (no person), so a test
     * can have more than a page of them.
     */
    public function addActivity(Request $request): JsonResponse
    {
        $count = min(max($request->integer('count', 1), 1), 100);
        $summary = $request->string('summary', 'Browser test entry')->toString();

        foreach (range(1, $count) as $number) {
            ActivityRecorder::record(ActivityAction::Created, null, "{$summary} {$number}", actor: null);
        }

        return new JsonResponse(['added' => $count], 201);
    }

    /**
     * A person of their own for a test that signs in, out and in again, so
     * it neither shares the fixture accounts' limit of five sign-ins a
     * minute nor reuses their codes. With an authenticator app unless
     * `twoFactor` is false (then the studio holds them on the set-up
     * screen), and disabled if `disabled` is true (to be refused). Returns the test-only password's account, its app key and
     * recovery codes: this instance's throw-away values, like the password.
     *
     * A person without an app also gets a set-up link (setUpUrl), made by the
     * real App\Security\SetUpLinks, as an owner's reset would email it: the
     * password alone does not sign such an account in (security review
     * finding M-5), so a test opens the link first. It is returned here
     * instead of emailed, like the app key.
     */
    public function createPerson(Request $request): JsonResponse
    {
        $request->validate([
            'role' => ['sometimes', Rule::enum(UserRole::class)],
            'twoFactor' => ['sometimes', 'boolean'],
            'disabled' => ['sometimes', 'boolean'],
            'trustedDevices' => ['sometimes', 'array', 'max:20'],
            'trustedDevices.*' => ['string', 'max:100'],
        ]);

        StudioRoles::ensure();

        $fixtures = json_decode((string) file_get_contents(base_path(BrowserTestingSeeder::ACCOUNTS_FILE)), true);
        $password = is_array($fixtures) && is_string($fixtures['password'] ?? null) ? $fixtures['password'] : '';
        abort_if($password === '', 500, 'The fixture password could not be read.');

        $secret = $request->boolean('twoFactor', true)
            ? app(TwoFactorAuthenticationProvider::class)->generateSecretKey()
            : null;
        $codes = $secret === null ? [] : Collection::times(8, fn () => RecoveryCode::generate())->all();

        $person = new User;
        $person->forceFill([
            'name' => $request->string('name', 'Browser Person')->toString(),
            'email' => 'person-'.Str::lower(Str::random(12)).'@studio.e2e.test',
            'password' => Hash::make($password),
            'email_verified_at' => now(),
            'two_factor_secret' => $secret === null ? null : Fortify::currentEncrypter()->encrypt($secret),
            'two_factor_recovery_codes' => $secret === null ? null : Fortify::currentEncrypter()->encrypt((string) json_encode($codes)),
            'two_factor_confirmed_at' => $secret === null ? null : now(),
            'disabled_at' => $request->boolean('disabled') ? now() : null,
        ])->save();
        $person->syncRoles([$request->enum('role', UserRole::class, UserRole::Editor)->value]);

        // Devices trusted elsewhere, to fill the list. Their tokens are
        // made and thrown away here: no browser holds them.
        foreach ((array) $request->input('trustedDevices', []) as $index => $label) {
            TrustedDevice::query()->create([
                'user_id' => $person->id,
                'token_hash' => TrustedDevices::hash(TrustedDevices::newToken()),
                'label' => (string) $label,
                'ip_address' => '192.0.2.'.($index + 1),
                'last_used_at' => $index % 2 === 0 ? now()->subDays($index + 1) : null,
                'expires_at' => now()->addDays(TrustedDevices::DAYS - $index),
            ]);
        }

        return new JsonResponse([
            'id' => $person->id,
            'name' => $person->name,
            'email' => $person->email,
            'totpSecret' => $secret,
            'recoveryCodes' => $codes,
            'setUpUrl' => $secret === null ? SetUpLinks::issue($person) : null,
        ], 201);
    }

    /**
     * A person's trusted devices as stored: no token, only what the row
     * holds, so a test can check that revoking removed them.
     */
    public function trustedDevices(int $id): JsonResponse
    {
        return new JsonResponse(
            DB::table('trusted_devices')->where('user_id', $id)->orderBy('id')
                ->get(['id', 'label', 'last_used_at', 'expires_at'])
                ->all(),
        );
    }

    /**
     * The page's row as stored, and its pictures, removed ones included,
     * each with the address its small size has, or would have, on the
     * public site.
     */
    private function row(int $id, int $status = 200): JsonResponse
    {
        $row = DB::table('pages')->where('id', $id)->first();

        abort_if($row === null, 404);

        return new JsonResponse([...(array) $row, 'photos' => $this->photosOf('page_id', $id)], $status);
    }

    /**
     * The piece's authored thumbnail as stored, with how its files stand
     * and the address its large size has, or would have, on the public site.
     *
     * @return array<string, mixed>|null
     */
    private function thumbnailOf(int $artworkId): ?array
    {
        $thumbnail = ArtworkThumbnail::query()->where('artwork_id', $artworkId)->first();

        if ($thumbnail === null) {
            return null;
        }

        $publisher = app(PhotoPublisher::class);

        return [
            'photo_id' => $thumbnail->photograph_id,
            'crop' => $thumbnail->crop()->toArray(),
            'preset' => $thumbnail->preset,
            'mask' => $thumbnail->knownMask(),
            'hides_source' => $thumbnail->hides_source,
            'render_state' => $thumbnail->render_state->value,
            'current' => $thumbnail->isCurrent(),
            'sizes' => $thumbnail->renderedSizes(),
            'public_token' => $thumbnail->public_token,
            'public_large' => $publisher->disk()->url($publisher->publicPath($thumbnail->public_token, 'large')),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function photosOf(string $column, int $id): array
    {
        $publisher = app(PhotoPublisher::class);

        return array_values(Photograph::withTrashed()->where($column, $id)->orderBy('position')->orderBy('id')->get()
            ->map(fn (Photograph $photo) => [
                'id' => $photo->id,
                'state' => $photo->state->value,
                'position' => $photo->position,
                'label' => $photo->label,
                'caption' => $photo->caption,
                'face' => $photo->face?->value,
                'alt_text' => $photo->alt_text,
                'sizes_state' => $photo->sizes_state->value,
                'removed' => $photo->trashed(),
                'public_thumbnail' => $publisher->disk()->url($publisher->publicPath($photo->public_token, 'thumbnail')),
            ])->all());
    }
}
