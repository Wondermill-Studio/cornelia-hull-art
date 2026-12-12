<?php

namespace Database\Seeders;

use App\Enums\PageStatus;
use App\Enums\SettingKey;
use App\Models\Page;
use App\Pages\SystemPages;
use App\Support\SiteSettings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Starting words for the site's own pages, so that staging looks finished
 * and can be edited there in the studio (the owner's request, 12 December
 * 2026; D-292): the home page's headline and welcome, About, Contact,
 * Commissions, and first drafts of the shipping, returns and privacy pages.
 * Not part of DatabaseSeeder: run on purpose with
 * `php artisan db:seed --class=SiteContentSeeder --force`.
 *
 * The bio builds on the words Cornelia wrote in development; the rest is an
 * approximation from what the catalog shows (painted stones above all,
 * woodland and winter scenes, wildlife, farm animals and pets) and from how
 * the site works (orders shipped within the United States, payments taken
 * by Stripe, no tracking cookies). Every fact is meant to be checked and
 * changed in the studio; the policies are not legal advice.
 *
 * It only fills what is empty and never changes words that are there: a
 * setting already set, a page that already has a main text, a policy
 * already chosen. It never deletes anything. Safe to repeat.
 */
class SiteContentSeeder extends Seeder
{
    public function run(SiteSettings $settings): void
    {
        SystemPages::provision();

        DB::transaction(function () use ($settings): void {
            $this->home($settings);

            foreach (self::systemPages() as $slug => $content) {
                $page = Page::query()->where('slug', $slug)->first();

                if ($page !== null) {
                    $this->fill($page, $content);
                }
            }

            foreach (self::policies() as $kind => $content) {
                $this->policy($settings, SettingKey::from($kind.'_policy_page'), $content);
            }
        });
    }

    private function home(SiteSettings $settings): void
    {
        if ($settings->homeHeadline() === null) {
            $settings->set(SettingKey::HomeHeadline, self::HOME_HEADLINE);
            $this->say('Home headline written.');
        }

        if (trim($settings->homeText()) === '') {
            $settings->set(SettingKey::HomeText, self::HOME_TEXT);
            $this->say('Home welcome written.');
        }
    }

    /**
     * Gives a page with no main text its words, and puts it on the site.
     * A page that has words keeps them, and stays as it is.
     *
     * @param  array{title: string, intro: string, meta: string, body: string}  $content
     */
    private function fill(Page $page, array $content): bool
    {
        if ($page->trashed() || trim(strip_tags((string) $page->body)) !== '') {
            return false;
        }

        $page->title = $content['title'];
        $page->intro = blank($page->intro) ? $content['intro'] : $page->intro;
        $page->meta_description = blank($page->meta_description) ? $content['meta'] : $page->meta_description;
        $page->body = $content['body'];
        $page->status === PageStatus::Published ? $page->save() : $page->publish();
        $this->say("{$content['title']} written and on the site.");

        return true;
    }

    /**
     * A policy that is not chosen yet: its page (found by its address, or
     * made), given words if it has none, put on the site and chosen.
     *
     * @param  array{title: string, slug: string, intro: string, meta: string, body: string}  $content
     */
    private function policy(SiteSettings $settings, SettingKey $key, array $content): void
    {
        if ($settings->policyPageId($key) !== null) {
            return;
        }

        $page = Page::query()->where('slug', $content['slug'])->first();

        if ($page === null) {
            $page = (new Page)->forceFill(['title' => $content['title'], 'slug' => $content['slug']]);
            $page->save();
        }

        if (! $this->fill($page, $content) && ! $page->isOnSite()) {
            // Her own words, but not on the site: not chosen, so nothing links to a page that is not there.
            return;
        }

        $settings->set($key, $page->getKey());
        $this->say("{$content['title']} chosen as the {$key->value}.");
    }

    private function say(string $line): void
    {
        $this->command?->info($line);
    }

    /** One line at the top of the home page (SettingKey::HomeHeadline, at most 100 characters). */
    public const HOME_HEADLINE = 'Painted stones, woodland scenes and little creatures, made by hand';

    /** The home page's welcome (plain text, at most 600 characters). */
    public const HOME_TEXT = <<<'TEXT'
        Welcome to my studio. I paint the quiet beauty I find in the world around me: birches and aspens in the snow, still lakes at first light, woodland wildlife, farmyard animals, and the occasional bit of whimsy.

        Most of my work is painted on smooth stones, each one chosen for its shape, so no two pieces are ever alike. Take your time looking around, and if something speaks to you, I would love to hear from you.
        TEXT;

    /**
     * About, Contact and Commissions: the system pages (App\Pages\SystemPages).
     *
     * @return array<string, array{title: string, intro: string, meta: string, body: string}>
     */
    public static function systemPages(): array
    {
        return [
            'about' => [
                'title' => 'About',
                'intro' => 'Finding beauty in the everyday, one painted stone at a time.',
                'meta' => 'Cornelia Hull paints stones, small objects and pictures of woodland scenes, wildlife and animals, finding beauty in everyday things.',
                'body' => <<<'HTML'
                    <h2>Finding beauty in the everyday</h2>
                    <p>I have always been drawn to the quiet beauty of the world around me: the changing colors of the seasons, the gentle movement of water, the texture of bark and branches, and the way light can turn an ordinary moment into something extraordinary.</p>
                    <p>Painting has become my way of exploring and sharing that beauty. Through color, texture and composition I try to capture not only what I see but also what I feel. I find inspiration in nature, in familiar places and cherished memories, and in the small details of life that are so easily overlooked.</p>
                    <h2>Painting on stone</h2>
                    <p>Most of my work begins with a stone. I look for smooth stones with a shape that suggests something: the curve of a sleeping rabbit, the slope of a hillside, a flat face that could hold a winter lake. Each one is different, so each painting has to find its own way around the stone's edges and contours.</p>
                    <p>Some become tiny scenes you can hold in the palm of your hand: birch groves, aspens beside a winding stream, misty lakes at first light. Others become the animals themselves: chicks, pigs, mice, cats, deer and other woodland creatures. Every stone is painted by hand, sealed to protect it, and signed.</p>
                    <h2>Other surfaces</h2>
                    <p>Alongside the stones I paint small objects and work on paper and canvas: landscapes, wildlife, beloved pets, and now and then something simply for fun. A few of my designs are also offered in a series, painted to order, so the same favorite can be made again for someone new.</p>
                    <h2>My creative journey</h2>
                    <p>Art has been a thread woven through my life. Over the years my practice has grown through experimentation, curiosity and a willingness to try new ways of working. Each piece is a chance to explore something different, whether a new combination of colors, an unfamiliar technique, or a fresh look at a familiar subject.</p>
                    <p>My approach is often intuitive. I may begin with a particular image in mind, but I enjoy letting a painting develop its own character as I work. Some of the most meaningful discoveries happen in the unexpected moments along the way.</p>
                    <h2>From my studio to your home</h2>
                    <p>For me, making art is both a personal experience and a way of connecting with others. I hope my work brings a sense of warmth, peace and wonder, or perhaps a fond memory, to the people who find it.</p>
                    <p>There is something especially lovely about knowing that a piece I have made has found a place in someone else's life and home. Thank you for taking the time to explore my work and to share in this little corner of my creative world.</p>
                    <p><em>With warmth,</em><br>Cornelia Hull</p>
                    HTML,
            ],
            'contact' => [
                'title' => 'Contact',
                'intro' => 'I would love to hear from you.',
                'meta' => 'Get in touch with Cornelia Hull about a piece you have seen, a commission, or an order.',
                'body' => <<<'HTML'
                    <p>Whether you have a question about a piece you have seen here, would like to know whether something is still available, or have an idea for something special, please send me a note using the form below.</p>
                    <p>A few things that help me answer quickly:</p>
                    <ul>
                    <li><strong>About a piece:</strong> its title, so I know which one you mean.</li>
                    <li><strong>About an order:</strong> your order number, from your confirmation email.</li>
                    <li><strong>About a commission:</strong> the Commissions page has a form made just for that, with room for photographs.</li>
                    </ul>
                    <p>I read every message myself and usually reply within a few days. If you have not heard back within a week, please check your spam folder, or write to me again.</p>
                    HTML,
            ],
            'commissions' => [
                'title' => 'Commissions',
                'intro' => 'A painted stone made just for you: a beloved pet, a favorite place, or an idea of your own.',
                'meta' => 'Commission a hand-painted stone or small painting from Cornelia Hull: a pet, a favorite place, or an idea of your own.',
                'body' => <<<'HTML'
                    <p>Some of my favorite pieces began with someone else's story. If you would like something painted just for you, I would be glad to hear about it.</p>
                    <h2>What I paint on commission</h2>
                    <ul>
                    <li><strong>Pets and animals:</strong> a dog, cat, horse or farmyard friend, painted on a stone you can keep close.</li>
                    <li><strong>Favorite places:</strong> a lake, a woodland path, a view from a window that means something to you.</li>
                    <li><strong>Gifts and keepsakes:</strong> something small and personal for a birthday, a memorial or a thank you.</li>
                    </ul>
                    <h2>How it works</h2>
                    <ol>
                    <li>Tell me what you have in mind using the form below. Clear photographs help a great deal, especially for pets: a few taken in good daylight, at the animal's eye level, are ideal.</li>
                    <li>I will reply to talk it over, suggest a size and a stone, and let you know the price and roughly how long it will take.</li>
                    <li>Once you are happy with the details, you can pay securely online and I will begin painting.</li>
                    <li>When it is finished, I will send you a photograph before it is carefully packed and shipped to you.</li>
                    </ol>
                    <p>Every commission is painted by hand, so it takes a little time: usually a few weeks, depending on the piece and on how many I am working on. If you need it by a particular date, please mention it in your request.</p>
                    HTML,
            ],
        ];
    }

    /**
     * The shipping, returns and privacy pages (App\Shop\PolicyPages), by
     * the setting that chooses them. First drafts for the owner to check.
     *
     * @return array<string, array{title: string, slug: string, intro: string, meta: string, body: string}>
     */
    public static function policies(): array
    {
        return [
            'shipping' => [
                'title' => 'Shipping',
                'slug' => 'shipping',
                'intro' => 'How your piece is packed and sent.',
                'meta' => 'How Cornelia Hull packs and ships original art and prints within the United States.',
                'body' => <<<'HTML'
                    <h2>Where I ship</h2>
                    <p>I currently ship within the United States. If you live elsewhere and have your heart set on a piece, please get in touch and I will see what I can do.</p>
                    <h2>Cost</h2>
                    <p>Shipping is charged at one flat rate per order, shown in your cart before you pay, however many pieces you choose.</p>
                    <h2>When it ships</h2>
                    <p>Pieces that are ready are usually packed and sent within three to five business days of your order. Pieces painted to order and commissions ship once they are finished; I will let you know how long to expect when you order.</p>
                    <p>When your order is on its way you will receive an email with its tracking number.</p>
                    <h2>Packing</h2>
                    <p>Every piece is wrapped by hand and cushioned on all sides so that it arrives safely. Painted stones are heavier than they look, so I pack them snugly in sturdy boxes.</p>
                    <h2>If something goes wrong</h2>
                    <p>If your parcel arrives damaged, or does not arrive, please contact me within seven days of its expected delivery, with photographs of any damage and of the packaging. I will make it right. The Returns page explains how.</p>
                    HTML,
            ],
            'returns' => [
                'title' => 'Returns',
                'slug' => 'returns',
                'intro' => 'If a piece is not right for you.',
                'meta' => 'Returns and refunds for original art and prints from Cornelia Hull.',
                'body' => <<<'HTML'
                    <p>I want you to love what you receive. If a piece is not right for you, here is how returns work.</p>
                    <h2>Original pieces and prints</h2>
                    <p>You may return an original piece or a print within 14 days of delivery. Please contact me first so that I know it is coming. The piece needs to come back in the condition it arrived in, carefully packed; the original packing is ideal.</p>
                    <p>Return shipping is paid by you, unless the piece arrived damaged or is not what you ordered.</p>
                    <h2>Commissions and pieces painted to order</h2>
                    <p>Because these are made just for you, they cannot be returned unless they arrive damaged or differ from what we agreed. I send a photograph of every commission before it ships, so that any changes can be made first.</p>
                    <h2>Damage in transit</h2>
                    <p>If your piece arrives damaged, please contact me within seven days of delivery, with photographs of the piece and the packaging. I will arrange a repair, a replacement where one is possible, or a full refund.</p>
                    <h2>Refunds</h2>
                    <p>Once a return reaches me and I have checked it, I will refund the price of the piece to the card you paid with. Your bank may take a few business days to show it. Shipping charges are refunded only when the return is because of damage or a mistake on my part.</p>
                    HTML,
            ],
            'privacy' => [
                'title' => 'Privacy',
                'slug' => 'privacy',
                'intro' => 'What this site collects, and why.',
                'meta' => 'How the Cornelia Hull website collects, uses and protects the personal information of visitors and buyers.',
                'body' => <<<'HTML'
                    <p>This is a small, personal website, and it collects only what it needs to answer your messages and send you what you buy.</p>
                    <h2>What is collected</h2>
                    <ul>
                    <li><strong>Messages and requests:</strong> when you use the contact or commission forms, your name, email address, your message and any photographs you send.</li>
                    <li><strong>Orders:</strong> your name, email address, shipping address and what you bought.</li>
                    <li><strong>Payments:</strong> handled by Stripe. Your card details go straight to Stripe and never reach this site. Stripe's own privacy policy applies to the information it processes.</li>
                    </ul>
                    <h2>How it is used</h2>
                    <p>Only to reply to you, to make and send your order, to keep the records the law requires, and to send you emails about your order or request. You will not be added to any mailing list, and your information is never sold or shared for marketing.</p>
                    <h2>Cookies</h2>
                    <p>The site uses only the cookies it needs to work: one that keeps your cart and your visit together, and one that protects the forms from misuse. There are no advertising or tracking cookies and no third-party analytics.</p>
                    <h2>How long it is kept</h2>
                    <p>Messages are kept for as long as they are useful for answering you. Order records are kept for as long as tax and accounting rules require.</p>
                    <h2>Your choices</h2>
                    <p>You may ask to see the information held about you, to correct it, or to have it deleted where the law allows. Please use the Contact page and I will help.</p>
                    HTML,
            ],
        ];
    }
}
