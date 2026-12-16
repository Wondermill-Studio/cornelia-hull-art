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
    | `default_theme` is the fallback default theme until one is chosen in
    | Site settings (App\Support\Themes::active()). Visitors can also pick
    | another theme on the public site; their choice is remembered in a cookie
    | (App\Support\Themes::COOKIE) while new visitors see the saved default.
    | `swatch` is the dot colour shown in the public footer theme picker.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Deployment target
    |--------------------------------------------------------------------------
    |
    | Which of the site's places this is (D-271): "development" (the
    | default) on a developer's machine and in tests, "staging" or
    | "production" on the host. Both hosted targets run with
    | APP_ENV=production, so this, not APP_ENV, tells them apart. Live
    | payments need "production"; staging must restrict its mail
    | (MAIL_ONLY_TO) and production must not; neither renders on the server
    | (D-282). `php artisan site:check-target` checks a target's settings,
    | and the database is marked with the same name once the site is
    | installed (`site:mark-target`). See App\Support\DeploymentTarget.
    |
    | target_hosts: the address each hosted target answers on. APP_URL must
    | be https:// and use it.
    |
    */

    'target' => env('SITE_TARGET', 'development'),

    'target_hosts' => [
        'staging' => 'staging.corneliahull.com',
        'production' => 'corneliahull.com',
    ],

    'default_theme' => 'morning-mist',

    // The look for a visitor who has chosen none and whose browser asks for
    // dark pages (prefers-color-scheme), until Site settings says otherwise
    // (App\Support\Themes::darkForRequest()). Null: the same for everyone.
    'default_dark_theme' => 'blue-hour',

    'themes' => [
        'morning-mist' => [
            'name' => 'Morning Mist & Spruce',
            'scheme' => 'light',
            'background' => '#e6eae7',
            'swatch' => '#4c746a',
            'description' => 'Silver-sage morning mist, feathery conifers, and still water.',
            'headline' => 'Stillness, painted on stone',
            'fonts' => [
                'Lora' => ['normal' => [400], 'italic' => [400]],
                'Mulish' => ['normal' => [400, 600]],
            ],
        ],
        'birch-shore' => [
            'name' => 'Birch Shore & Quiet Water',
            'scheme' => 'light',
            'background' => '#eceeeb',
            'swatch' => '#6e8da3',
            'description' => 'White paper birches and pale gold leaves over slate water.',
            'headline' => 'Quiet water, painted on stone',
            'fonts' => [
                'Cormorant Garamond' => ['normal' => [500, 600], 'italic' => [500]],
                'Source Sans 3' => ['normal' => [400, 600]],
            ],
        ],
        'rose-dawn' => [
            'name' => 'Rose Dawn Over the Peaks',
            'scheme' => 'light',
            'background' => '#f0ebe8',
            'swatch' => '#b8707a',
            'description' => 'Dusty-rose dawn light over granite peaks and warm alabaster.',
            'headline' => 'First light over quiet water',
            'fonts' => [
                'Newsreader' => ['normal' => [400], 'italic' => [400]],
                'Work Sans' => ['normal' => [400, 500, 600]],
            ],
        ],
        'meadow-stone' => [
            'name' => 'Meadow & River Stone',
            'scheme' => 'light',
            'background' => '#f0ece4',
            'swatch' => '#a6853c',
            'description' => 'Warm raw linen, sunlit ochre meadows, and mossy river boulders.',
            'headline' => 'Small wild worlds, painted on stone',
            'fonts' => [
                'Spectral' => ['normal' => [400], 'italic' => [400]],
                'Plus Jakarta Sans' => ['normal' => [400, 600]],
            ],
        ],
        'blue-hour' => [
            'name' => 'Blue Hour & Deep Pines',
            'scheme' => 'dark',
            'background' => '#151d26',
            'swatch' => '#263a52',
            'description' => 'Smoky slate-indigo twilight with warm ivory ink and antique gold.',
            'headline' => 'Where the evening light lingers',
            'fonts' => [
                'EB Garamond' => ['normal' => [400, 500], 'italic' => [400]],
                'Source Sans 3' => ['normal' => [400, 600]],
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
        'tagline' => 'Tiny treasures • Gathered wonders • Wild enchantment',
        'about_quote' => null,
        'about_blurb' => null,
        'contact_email' => null,
        'shipping_flat_cents' => 0,
        'shop_enabled' => false,
    ],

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
    | site runs with APP_ENV=production, so the default is on only where
    | SITE_TARGET is also "production"; site:check-target refuses a staging
    | site that allows it. See App\Site\SearchEngines.
    |
    */

    'allow_indexing' => (bool) env('SITE_ALLOW_INDEXING', env('APP_ENV', 'production') === 'production' && env('SITE_TARGET') === 'production'),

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
