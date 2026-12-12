<?php

namespace App\Console\Commands;

use App\Payments\Exceptions\GatewayNotAvailable;
use App\Payments\Gateways;
use App\Payments\Stripe\StripeConfig;
use App\Support\DeploymentTarget;
use App\Support\MailReadiness;
use App\Support\SiteSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * For whoever deploys the site: are this target's settings what its name
 * says they must be (D-271)? The release tool runs it on the host: at an
 * installation before anything is migrated (then only the faults of an
 * empty database are let through) and again before anything is served;
 * at a deploy, with the site closed, before it reopens. It refuses to go
 * on unless it passes.
 *
 * It checks the target's name against APP_ENV, debugging, the application
 * key and the address; that a hosted target does not render on the server
 * (D-282) and that staging keeps search engines away; the mail rules of
 * site:check-mail with the target's own (MAIL_ONLY_TO on staging, never on
 * production); that payments can be taken in the way the target allows
 * (test payments only, unless it is production; or none at all while
 * nothing is configured and the shop is off); and that the database
 * belongs to this target (site:mark-target).
 *
 * It only reads, and prints no secret: settings are named, never shown.
 * Exit code 0 only when nothing is wrong. Warnings do not fail it.
 */
#[Signature('site:check-target {--json : Print the result as JSON, for the release tool}')]
#[Description('Check that this deployment target\'s settings match its name (reads only; prints no secrets)')]
class CheckTarget extends Command
{
    /** @var list<string> */
    private array $faults = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> */
    private array $passed = [];

    public function handle(Config $config, MailReadiness $mail, Gateways $gateways): int
    {
        $target = DeploymentTarget::from($config);
        $hosted = DeploymentTarget::isHosted($target);
        $production = $this->laravel->environment('production');

        if (! DeploymentTarget::isKnown($target)) {
            $this->fault('SITE_TARGET names no target: it must be "development", "staging" or "production".');
        } elseif ($hosted !== $production) {
            $this->fault($hosted
                ? 'SITE_TARGET is "'.$target.'" but APP_ENV is not "production": both hosted targets run as production.'
                : 'APP_ENV is "production" but SITE_TARGET is "'.$target.'": say whether this is staging or production.');
        } else {
            $this->pass('SITE_TARGET is "'.$target.'" and APP_ENV agrees.');
        }

        if ($hosted) {
            $this->checkHosted($config, $target);
        }

        $this->checkMail($mail, $hosted);
        $this->checkPayments($config, $gateways, $target, $production);
        $this->checkMarker($target, $hosted);

        return $this->finish($target);
    }

    private function checkHosted(Config $config, string $target): void
    {
        $config->get('app.debug')
            ? $this->fault('APP_DEBUG is on: a hosted site would show visitors its errors and settings.')
            : $this->pass('APP_DEBUG is off.');

        trim((string) $config->get('app.key')) === ''
            ? $this->fault('APP_KEY is not set.')
            : $this->pass('APP_KEY is set.');

        $url = (string) $config->get('app.url');
        $expected = $config->get('site.target_hosts.'.$target);
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        if ($scheme !== 'https' || ! is_string($host) || strtolower($host) !== $expected) {
            $this->fault('APP_URL must be https://'.$expected.' on '.$target.'; it is '.($url === '' ? 'empty' : $url).'.');
        } else {
            $this->pass('APP_URL is '.$url.'.');
        }

        $config->get('inertia.ssr.enabled')
            ? $this->fault('Server rendering is on (INERTIA_SSR_ENABLED). Hosted targets run without it (D-282): the host has no dependable way to keep Node running.')
            : $this->pass('Server rendering is off (D-282).');

        if ($target === DeploymentTarget::STAGING && $config->get('site.allow_indexing')) {
            $this->fault('Search engines are allowed on staging: set SITE_ALLOW_INDEXING=false.');
        } elseif ($target === DeploymentTarget::PRODUCTION && ! $config->get('site.allow_indexing')) {
            $this->caution('Search engines are asked to stay away (SITE_ALLOW_INDEXING=false). Right before launch; not after.');
        } else {
            $this->pass('Search engines: '.($config->get('site.allow_indexing') ? 'allowed' : 'kept away').'.');
        }
    }

    private function checkMail(MailReadiness $mail, bool $hosted): void
    {
        $faults = $mail->faults();

        if ($faults === []) {
            $this->pass('Mail: nothing wrong (site:check-mail).');

            return;
        }

        foreach ($faults as $fault) {
            // A developer's machine is not meant to send real mail.
            $hosted ? $this->fault('Mail: '.$fault) : $this->caution('Mail: '.$fault);
        }
    }

    private function checkPayments(Config $config, Gateways $gateways, string $target, bool $production): void
    {
        try {
            $gateways->current();
        } catch (GatewayNotAvailable $why) {
            if ($this->noGatewayAndTheShopOff($config, $gateways)) {
                $this->pass('Payments: none can be taken. No payment gateway is set and the shop is off; turning it on is refused until one is.');

                return;
            }

            $this->fault('Payments: '.$why->getMessage());

            return;
        } catch (Throwable) {
            $this->fault('Payments: the payment gateway could not be set up.');

            return;
        }

        if ($gateways->name() !== Gateways::STRIPE) {
            $this->pass('Payments: the fake gateway, which takes no money.');

            return;
        }

        $mode = StripeConfig::from($config, $production)->mode;

        if ($target !== DeploymentTarget::PRODUCTION && $mode !== StripeConfig::TEST) {
            $this->fault('Payments: Stripe is in '.$mode.' mode on '.$target.'.');
        } else {
            $this->pass('Payments: Stripe in '.$mode.' mode.');
        }
    }

    /**
     * A hosted target may start with no payment gateway at all, as staging
     * does until Stripe's test keys are set: the fake gateway is refused in
     * production, so no payment can begin, and the shop cannot be turned on
     * without a gateway (App\Shop\ShopReadiness). Only when nothing names
     * a gateway or sets a Stripe key, and the shop is off: a gateway named
     * by mistake, or a key of the wrong kind, is still a fault.
     */
    private function noGatewayAndTheShopOff(Config $config, Gateways $gateways): bool
    {
        if ($gateways->name() !== Gateways::FAKE
            || filled($config->get('shop.gateway'))
            || filled($config->get('shop.stripe.secret'))) {
            return false;
        }

        try {
            return ! app(SiteSettings::class)->shopEnabled();
        } catch (Throwable) {
            return false;
        }
    }

    private function checkMarker(string $target, bool $hosted): void
    {
        try {
            $marker = DB::table('settings')->where('key', DeploymentTarget::MARKER_KEY)->value('value');
        } catch (Throwable) {
            $this->fault('Database: it cannot be read, or it has no settings table yet.');

            return;
        }

        $marked = is_string($marker) ? json_decode($marker) : null;

        if ($marker === null) {
            $hosted
                ? $this->caution('Database: not yet marked as '.$target.'\'s. Run site:mark-target once the site is installed.')
                : $this->pass('Database: not marked, as a development database need not be.');
        } elseif ($marked !== $target) {
            $this->fault('Database: it belongs to '.(is_string($marked) ? '"'.$marked.'"' : 'an unreadable target').', not to "'.$target.'". This target may be set up with another one\'s database.');
        } else {
            $this->pass('Database: marked as '.$target.'\'s.');
        }
    }

    private function finish(string $target): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode([
                'target' => $target,
                'passed' => $this->faults === [],
                'faults' => $this->faults,
                'warnings' => $this->warnings,
                'checked' => $this->passed,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->line('Target: '.$target);

            foreach ($this->passed as $line) {
                $this->line('  ok    '.$line);
            }

            foreach ($this->warnings as $line) {
                $this->warn('  warn  '.$line);
            }

            foreach ($this->faults as $line) {
                $this->error('  FAULT '.$line);
            }

            $this->faults === [] ? $this->info('Nothing wrong was found.') : $this->error(count($this->faults).' fault(s).');
        }

        return $this->faults === [] ? self::SUCCESS : self::FAILURE;
    }

    private function fault(string $message): void
    {
        $this->faults[] = $message;
    }

    private function caution(string $message): void
    {
        $this->warnings[] = $message;
    }

    private function pass(string $message): void
    {
        $this->passed[] = $message;
    }
}
