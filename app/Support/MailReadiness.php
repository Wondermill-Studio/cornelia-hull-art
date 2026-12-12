<?php

namespace App\Support;

use Illuminate\Contracts\Config\Repository as Config;
use Throwable;

/**
 * Whether the site's email is set up to go live: who it is sent from, how
 * it is sent, and where a reply goes. Read by `site:check-mail` (for
 * whoever deploys the site) and, in production, by the studio's Home, so
 * that an example sender or a reply with nowhere to go never becomes the
 * live configuration unnoticed.
 *
 * Faults, each in a sentence naming the setting to change:
 *
 * - The sender (MAIL_FROM_ADDRESS) is missing, not an address, or an
 *   example or reserved one (the framework's `hello@example.com`, any
 *   `example.com`, `.example`, `.test`, `.invalid` or `.localhost`
 *   address): emails would come from an address nobody owns, and a reply
 *   would go there.
 * - The sender's name (MAIL_FROM_NAME) is empty or the framework's
 *   "Laravel".
 * - The mailer (MAIL_MAILER) is not defined, only writes emails down
 *   (`log`, `array`, by its transport), or sends by SMTP to this machine
 *   or a development catcher (Mailpit).
 * - A reply address set for every email (`mail.reply_to`, which the
 *   framework honours though config/mail.php does not set it) is an
 *   example or reserved one.
 * - The site's contact email (Site settings) is an example or reserved
 *   address; or there is none while the shop or commission requests are
 *   on, so nobody is emailed the news of an order or a request.
 *
 * Nothing is refused for any of them: local development writes email to
 * the log or to Mailpit, and the browser tests' own instance sends from a
 * reserved address on purpose. The command and Home say what is wrong.
 */
final class MailReadiness
{
    /** Domains kept for examples (RFC 2606), with any address under them. */
    private const EXAMPLE_DOMAINS = ['example.com', 'example.net', 'example.org'];

    /** Top-level names that never reach the internet (RFC 2606, RFC 6761). */
    private const RESERVED_ENDINGS = ['example', 'test', 'invalid', 'localhost'];

    /** Mailers that keep an email rather than send it. */
    private const NOT_SENDING = ['log', 'array'];

    public function __construct(
        private readonly Config $config,
        private readonly SiteSettings $settings,
    ) {}

    /**
     * What is wrong, in sentences naming the setting; empty when nothing is.
     *
     * @return list<string>
     */
    public function faults(): array
    {
        return [...$this->settingsOfTheHost(), ...$this->settingsOfTheSite()];
    }

    /**
     * What is wrong in the host's settings (the environment): what only
     * whoever looks after the site can put right.
     *
     * @return list<string>
     */
    public function settingsOfTheHost(): array
    {
        $faults = [];

        $from = trim((string) $this->config->get('mail.from.address'));

        if ($from === '') {
            $faults[] = 'MAIL_FROM_ADDRESS is not set: the site’s emails would have no sender.';
        } elseif (filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            $faults[] = 'MAIL_FROM_ADDRESS ('.$from.') is not an email address.';
        } elseif (self::isPlaceholder($from)) {
            $faults[] = 'MAIL_FROM_ADDRESS ('.$from.') is an example or reserved address: set the address the site’s emails are really sent from, on the site’s own domain.';
        }

        $name = trim((string) $this->config->get('mail.from.name'));

        if ($name === '' || $name === 'Laravel') {
            $faults[] = 'MAIL_FROM_NAME is '.($name === '' ? 'empty' : 'the framework’s default, “Laravel”').': set the name the emails are from, such as the site’s name.';
        }

        $faults = [...$faults, ...$this->mailerFaults((string) $this->config->get('mail.default'))];

        $faults = [...$faults, ...$this->targetFaults()];

        $replyTo = trim((string) $this->config->get('mail.reply_to.address'));

        if ($replyTo !== '' && self::isPlaceholder($replyTo)) {
            $faults[] = 'The reply address set for every email (mail.reply_to, '.$replyTo.') is an example or reserved address: replies would go there.';
        }

        return $faults;
    }

    /**
     * What the deployment target asks of the mail (D-271): staging writes
     * only to the addresses MAIL_ONLY_TO lists, production to everyone, and
     * a production site must say which target it is.
     *
     * @return list<string>
     */
    private function targetFaults(): array
    {
        $target = DeploymentTarget::from($this->config);
        $restricted = trim((string) $this->config->get('site.mail.only_to')) !== '';

        return match (true) {
            $target === DeploymentTarget::PRODUCTION && $restricted => ['MAIL_ONLY_TO is set on the production site (SITE_TARGET=production): buyers and correspondents would not receive their emails. It is for private staging only.'],
            $target === DeploymentTarget::STAGING && ! $restricted => ['MAIL_ONLY_TO is empty on staging (SITE_TARGET=staging): a private staging site writes only to the addresses listed there.'],
            app()->environment('production') && ! DeploymentTarget::isHosted($target) => ['SITE_TARGET is not "staging" or "production" on a site running in production: say which one this is.'],
            default => [],
        };
    }

    /**
     * Whether the mailer named by MAIL_MAILER is one config/mail.php
     * defines, and really sends: its transport, not only its name, and for
     * SMTP a server that is not this machine or a development catcher. A
     * failover mailer is judged by its first mailer, which is the one used
     * while it works; a round robin by every one of its mailers.
     *
     * @return list<string>
     */
    private function mailerFaults(string $name, string $within = ''): array
    {
        $said = $within === ''
            ? 'MAIL_MAILER is “'.$name.'”'
            : 'The mailer “'.$within.'” uses “'.$name.'”';
        $mailer = $this->config->get('mail.mailers.'.$name);

        if (! is_array($mailer)) {
            return [$said.', which config/mail.php does not define: no email could be sent.'];
        }

        $transport = (string) ($mailer['transport'] ?? '');

        if (in_array($transport, self::NOT_SENDING, true)) {
            return [$said.', which keeps emails instead of sending them.'];
        }

        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            $members = array_values(array_map('strval', (array) ($mailer['mailers'] ?? [])));

            if ($members === []) {
                return [$said.', which lists no mailers to send with.'];
            }

            if ($within !== '') {
                return [];
            }

            $judged = $transport === 'failover' ? [$members[0]] : $members;

            return array_merge(...array_map(fn (string $member) => $this->mailerFaults($member, $name), $judged));
        }

        if ($transport === 'smtp') {
            $url = trim((string) ($mailer['url'] ?? ''));
            $host = $url !== ''
                ? (string) parse_url($url, PHP_URL_HOST)
                : trim((string) ($mailer['host'] ?? ''));

            if (self::isLocalHost($host)) {
                return [$said.', whose server (MAIL_HOST'.($url !== '' ? ' or MAIL_URL' : '').', '.($host === '' ? 'not set' : $host).') is this machine or a development mail catcher: set the provider’s server.'];
            }
        }

        return [];
    }

    /** A mail server name that never reaches anyone outside: this machine, a catcher, a reserved name. */
    public static function isLocalHost(string $host): bool
    {
        $host = strtolower(trim($host, " \t\n\r\0\x0B[]."));

        if ($host === '' || in_array($host, ['localhost', 'mailpit', 'mailhog', 'mailcatcher', '0.0.0.0', '::1'], true)) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false;
        }

        $parts = explode('.', $host);

        return in_array(end($parts), [...self::RESERVED_ENDINGS, 'local'], true);
    }

    /**
     * What is wrong in Site settings, which she can put right herself.
     *
     * @return list<string>
     */
    public function settingsOfTheSite(): array
    {
        $faults = [];

        try {
            $contact = trim((string) $this->settings->contactEmail());
            $takesOrders = $this->settings->shopEnabled() || $this->settings->commissionsEnabled();
        } catch (Throwable) {
            $faults[] = 'Site settings could not be read (is the database reachable?), so the contact email was not checked.';

            return $faults;
        }

        if ($contact !== '' && self::isPlaceholder($contact)) {
            $faults[] = 'The contact email in Site settings ('.$contact.') is an example or reserved address: the studio’s emails and buyers’ replies would go there.';
        } elseif ($contact === '' && $takesOrders) {
            $faults[] = 'The shop or commission requests are on and Site settings has no contact email: nobody is emailed when an order is paid or a request arrives.';
        }

        return $faults;
    }

    /** Whether an address belongs to a domain kept for examples or tests. */
    public static function isPlaceholder(string $address): bool
    {
        $at = strrpos($address, '@');
        $domain = strtolower(rtrim($at === false ? '' : substr($address, $at + 1), '.'));

        if ($domain === '') {
            return true;
        }

        foreach (self::EXAMPLE_DOMAINS as $example) {
            if ($domain === $example || str_ends_with($domain, '.'.$example)) {
                return true;
            }
        }

        $parts = explode('.', $domain);

        return in_array(end($parts), self::RESERVED_ENDINGS, true);
    }
}
