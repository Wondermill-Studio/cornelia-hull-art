<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Themes
    |--------------------------------------------------------------------------
    |
    | Each theme is a set of CSS variables in resources/css/themes/{slug}.css
    | plus scenery in public/themes/{slug}/. Adding a theme means adding both
    | and one entry here; nothing else in the app refers to a theme by name.
    | See docs/theming.md.
    |
    | `scheme` tells the browser (and Tailwind's dark: variant) whether the
    | palette is light or dark. `background` paints the page before the CSS
    | loads. `fonts` lists the Bunny font families and the weights per style
    | the theme uses; Vite downloads and self-hosts them at build time.
    | `headline` is the words on the home page that go with the theme, used
    | until Studio -> Site settings holds a headline of her own.
    |
    | `default_theme` is the one place that names the theme the site shows
    | until one is chosen in Site settings (App\Support\Themes::active()).
    |
    */

    'default_theme' => 'misty-lake',

    'themes' => [
        'misty-lake' => [
            'name' => 'Misty lake at first light',
            'scheme' => 'light',
            'background' => '#e4eae8',
            'description' => 'Soft sage mist over still water. Lora and Mulish.',
            'headline' => 'Stillness, painted on stone',
            'fonts' => [
                'Lora' => ['normal' => [400], 'italic' => [400]],
                'Mulish' => ['normal' => [400, 600]],
            ],
        ],
        'alpine-dusk' => [
            'name' => 'Alpine dusk',
            'scheme' => 'dark',
            'background' => '#171d30',
            'description' => 'Deep indigo evening with warm gold light. Cormorant Garamond and Source Sans.',
            'headline' => 'Where the evening light lingers',
            'fonts' => [
                'Cormorant Garamond' => ['normal' => [500, 600], 'italic' => [500]],
                'Source Sans 3' => ['normal' => [400, 600]],
            ],
        ],
        'winter-birches' => [
            'name' => 'Winter birches',
            'scheme' => 'light',
            'background' => '#f4f6f8',
            'description' => 'Bright snow, pale birch and a cranberry accent. Spectral and Work Sans.',
            'headline' => 'Small wild worlds, painted on stone',
            'fonts' => [
                'Spectral' => ['normal' => [400], 'italic' => [300]],
                'Work Sans' => ['normal' => [400, 500, 600]],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Editable content defaults
    |--------------------------------------------------------------------------
    |
    | Owner-editable values not built yet, and what two of the shop's
    | settings are until one is stored (App\Enums\SettingKey): the shop is
    | off, and the flat shipping rate for an order is nothing. The theme and
    | the home headline are not here: the theme is `default_theme` above and
    | the headline belongs to each theme. Stored values in the `settings`
    | table override these.
    |
    */

    'defaults' => [
        'site_name' => 'Cornelia Hull',
        'tagline' => 'Painted stones · objects · paintings',
        'about_quote' => null,
        'about_blurb' => null,
        'contact_email' => null,
        'shipping_flat_cents' => 0,
        'shop_enabled' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Prices on the public site
    |--------------------------------------------------------------------------
    |
    | Whether the public pages show the price of a piece and of its prints.
    | Off until the owner decides otherwise (Phase 4 plan, question 1):
    | nothing can be bought before the shop exists, so the pages show only
    | whether a piece is available, sold or not for sale. While off, no
    | price leaves the server at all (App\Site). One setting.
    |
    */

    'show_prices' => (bool) env('SITE_SHOW_PRICES', false),

    /*
    |--------------------------------------------------------------------------
    | Two-factor "remember this device"
    |--------------------------------------------------------------------------
    |
    | After a successful authenticator code, a device can be trusted so the
    | code is not asked for again until this many days pass. The password is
    | still required whenever the session ends.
    |
    */

    'trusted_device_days' => (int) env('TRUSTED_DEVICE_DAYS', 90),

    /*
    |--------------------------------------------------------------------------
    | Email sent in a day
    |--------------------------------------------------------------------------
    |
    | The host's mailbox is documented as allowing about 100 messages a day
    | for the whole site (not yet verified on the account). Emails that
    | someone outside the studio can cause (password reset links, notices
    | that signing in is paused) stop for the day once this many emails of
    | any kind have been sent in it, so that invitations, set-up links and
    | replies still go out. Mail the studio's own people send is counted
    | but never held back. See App\Security\MailAllowance.
    |
    */

    'mail' => [
        'outsider_daily_limit' => (int) env('MAIL_OUTSIDER_DAILY_LIMIT', 40),

        // The only addresses the site may write to, separated by commas,
        // for a private staging site. Empty: no such list, and mail goes
        // out as usual. Recipients not on it are taken off each email, and
        // an email left with nobody is not sent. See
        // App\Security\MailOnlyTo.
        'only_to' => env('MAIL_ONLY_TO'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Search engines
    |--------------------------------------------------------------------------
    |
    | Whether search engines may list the site. On in production unless
    | switched off; off everywhere else. While off, /robots.txt asks every
    | crawler to stay away and every public page says "noindex". A staging
    | site that runs with APP_ENV=production must set SITE_ALLOW_INDEXING=false
    | (docs/hosting-verification.md). See App\Site\SearchEngines.
    |
    */

    'allow_indexing' => (bool) env('SITE_ALLOW_INDEXING', env('APP_ENV', 'production') === 'production'),

    /*
    |--------------------------------------------------------------------------
    | Messages from the Contact form
    |--------------------------------------------------------------------------
    |
    | The limits on the public Contact form (App\Inquiries\ReceiveInquiry,
    | D-147). No outside service is used.
    |
    | min_seconds:          a form sent sooner than this after its page was
    |                       made is asked to try again.
    | stamp_hours:          how long a page's form stays usable.
    | posts_per_address_per_hour: posts of the form from one network address,
    |                       accepted or refused, before any is looked at.
    |                       Never less than per_address_per_hour.
    | per_address_per_hour: messages accepted from one network address.
    | per_day:              messages accepted in a day, from everyone.
    | notices_per_day:      emails to the contact address about new messages;
    |                       each also counts in mail.outsider_daily_limit.
    |                       Messages past it are kept and shown in the
    |                       studio, just not emailed.
    |
    */

    'inquiries' => [
        'min_seconds' => (int) env('SITE_INQUIRY_MIN_SECONDS', 3),
        'stamp_hours' => (int) env('SITE_INQUIRY_STAMP_HOURS', 24),
        'posts_per_address_per_hour' => (int) env('SITE_INQUIRY_POSTS_PER_ADDRESS_PER_HOUR', 30),
        'per_address_per_hour' => (int) env('SITE_INQUIRIES_PER_ADDRESS_PER_HOUR', 5),
        'per_day' => (int) env('SITE_INQUIRIES_PER_DAY', 100),
        'notices_per_day' => (int) env('SITE_INQUIRY_NOTICES_PER_DAY', 20),
    ],

];
