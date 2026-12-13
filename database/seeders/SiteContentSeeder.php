<?php

namespace Database\Seeders;

use App\Enums\PageStatus;
use App\Enums\SettingKey;
use App\Models\Page;
use App\Pages\SystemPages;
use App\Support\SiteSettings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Starting words for the site's own pages, so that staging looks finished
 * and can be edited there in the studio (the owner's request, 12 December
 * 2026; D-292): the home page's headline and welcome, About, Contact,
 * Commissions, and first drafts of the shipping, returns and privacy pages.
 * Not part of DatabaseSeeder: run on purpose with
 * `php artisan db:seed --class=SiteContentSeeder --force`.
 *
 * The words themselves are the seed package in database/seeders/site-content
 * (D-293): site.json and one HTML file per page. The bio builds on the
 * words Cornelia wrote in development; the rest is an approximation from
 * what the catalog shows and from how the site works (orders shipped
 * within the United States, payments taken by Stripe, no tracking
 * cookies). Every fact is meant to be checked and changed in the studio;
 * the policies are not legal advice.
 *
 * It only fills what is empty and never changes words that are there: a
 * setting already set, a page that already has a main text, a policy
 * already chosen. It never deletes anything. Safe to repeat.
 * SiteContentReplaceSeeder is the one that writes over what is there.
 */
class SiteContentSeeder extends Seeder
{
    /** Whether the package's words go over words that are already there. */
    protected bool $replace = false;

    public function run(SiteSettings $settings): void
    {
        SystemPages::provision();

        DB::transaction(function () use ($settings): void {
            $this->fillHome($settings);

            foreach (self::systemPages() as $slug => $content) {
                $page = Page::withTrashed()->where('slug', $slug)->first();

                if ($page !== null) {
                    $this->fill($page, $content);
                }
            }

            foreach (self::policies() as $kind => $content) {
                $this->policy($settings, SettingKey::from($kind.'_policy_page'), $content);
            }
        });
    }

    private function fillHome(SiteSettings $settings): void
    {
        $home = self::home();

        if ($this->replace ? $settings->homeHeadline() !== $home['headline'] : $settings->homeHeadline() === null) {
            $settings->set(SettingKey::HomeHeadline, $home['headline']);
            $this->say('Home headline written.');
        }

        if ($this->replace ? $settings->homeText() !== $home['text'] : trim($settings->homeText()) === '') {
            $settings->set(SettingKey::HomeText, $home['text']);
            $this->say('Home welcome written.');
        }
    }

    /**
     * Gives a page with no main text its words, and puts it on the site.
     * A page that has words keeps them, and stays as it is, unless this is
     * the replacing seeder. A page in the trash is always left there.
     *
     * @param  array{title: string, intro: string, meta: string, body: string}  $content
     */
    private function fill(Page $page, array $content): bool
    {
        if ($page->trashed()) {
            $this->say("{$content['title']} is in the trash: left as it is.");

            return false;
        }

        if (! $this->replace && trim(strip_tags((string) $page->body)) !== '') {
            return false;
        }

        $page->title = $content['title'];
        $page->intro = $this->replace || blank($page->intro) ? $content['intro'] : $page->intro;
        $page->meta_description = $this->replace || blank($page->meta_description) ? $content['meta'] : $page->meta_description;
        $page->body = $content['body'];

        if ($page->status === PageStatus::Published && ! $page->isDirty()) {
            return true;
        }

        $page->status === PageStatus::Published ? $page->save() : $page->publish();
        $this->say("{$content['title']} written and on the site.");

        return true;
    }

    /**
     * A policy that is not chosen yet: its page (found by its address, or
     * made), given words if it has none, put on the site and chosen. The
     * replacing seeder does so whatever was chosen before.
     *
     * @param  array{title: string, slug: string, intro: string, meta: string, body: string}  $content
     */
    private function policy(SiteSettings $settings, SettingKey $key, array $content): void
    {
        if (! $this->replace && $settings->policyPageId($key) !== null) {
            return;
        }

        $page = Page::withTrashed()->where('slug', $content['slug'])->first();

        if ($page === null) {
            $page = (new Page)->forceFill(['title' => $content['title'], 'slug' => $content['slug']]);
            $page->save();
        }

        if (! $this->fill($page, $content) && ! $page->isOnSite()) {
            // Her own words, but not on the site: not chosen, so nothing links to a page that is not there.
            return;
        }

        if ($settings->policyPageId($key) !== $page->getKey()) {
            $settings->set($key, $page->getKey());
            $this->say("{$content['title']} chosen as the {$key->value}.");
        }
    }

    protected function say(string $line): void
    {
        $this->command?->info($line);
    }

    /**
     * The home page's headline (SettingKey::HomeHeadline, at most 100
     * characters) and welcome (plain text, at most 600 characters; kept
     * short, it sits on the opening picture).
     *
     * @return array{headline: string, text: string}
     */
    public static function home(): array
    {
        return self::package()['home'];
    }

    /**
     * About, Contact and Commissions: the system pages (App\Pages\SystemPages).
     *
     * @return array<string, array{title: string, slug: string, intro: string, meta: string, body: string}>
     */
    public static function systemPages(): array
    {
        return array_filter(self::pages(), fn (array $page): bool => $page['policy'] === null);
    }

    /**
     * The shipping, returns and privacy pages (App\Shop\PolicyPages), by
     * the setting that chooses them. First drafts for the owner to check.
     *
     * @return array<string, array{title: string, slug: string, intro: string, meta: string, body: string}>
     */
    public static function policies(): array
    {
        $policies = [];

        foreach (self::pages() as $page) {
            if ($page['policy'] !== null) {
                $policies[$page['policy']] = $page;
            }
        }

        return $policies;
    }

    /**
     * Every page of the package, by its address, with its main text.
     *
     * @return array<string, array{title: string, slug: string, policy: string|null, intro: string, meta: string, body: string}>
     */
    private static function pages(): array
    {
        $pages = [];

        foreach (self::package()['pages'] as $slug => $page) {
            $pages[$slug] = [
                'title' => $page['title'],
                'slug' => $slug,
                'policy' => $page['policy'] ?? null,
                'intro' => $page['intro'],
                'meta' => $page['meta'],
                'body' => trim(self::read("pages/{$slug}.html")),
            ];
        }

        return $pages;
    }

    /**
     * @return array{home: array{headline: string, text: string}, pages: array<string, array{title: string, intro: string, meta: string, policy?: string}>}
     */
    private static function package(): array
    {
        /** @var array{home: array{headline: string, text: string}, pages: array<string, array{title: string, intro: string, meta: string, policy?: string}>} */
        return json_decode(self::read('site.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function read(string $file): string
    {
        $path = database_path("seeders/site-content/{$file}");
        $contents = is_file($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw new RuntimeException("The site's seed package is missing [{$file}].");
        }

        return $contents;
    }
}
