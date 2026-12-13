<?php

namespace App\Atelier;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * What the site keeps of every package it was given, in its private
 * storage (the `local` disk: outside the web root, the releases and the
 * repository, and part of every backup): under `atelier/packages/<id>/`
 * the package's `catalog.json` exactly as it came, and `result.json`, a
 * data file that says what happened to each piece. The photos are not
 * kept a second time: they are in the source store.
 *
 * `result.json` is written again after every piece, so a run that stops
 * leaves a true record. For each piece it holds the last run's `outcome`
 * (complete, incomplete or left_alone, with why and which photos) and,
 * kept from run to run, `changed`: the state in which this package last
 * made or changed the piece. atelier:publish reads `changed`: a piece it
 * may publish was complete when a package last made or changed it.
 *
 * These files hold unpublished work. Nothing here is ever served.
 */
final class ImportRecords
{
    public const RESULT_FORMAT = 'atelier-catalog-sync-result';

    private const ROOT = 'atelier';

    /** @var resource|null */
    private $lock = null;

    public function disk(): Filesystem
    {
        return Storage::disk('local');
    }

    /**
     * One Atelier command at a time on a site. The lock goes when the
     * process ends, however it ends.
     *
     * @throws RuntimeException when another one is running
     */
    public function lock(): void
    {
        $this->disk()->makeDirectory(self::ROOT);
        $handle = fopen($this->disk()->path(self::ROOT.'/lock'), 'c');

        if ($handle === false || ! flock($handle, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another Atelier command is running on this site. Nothing was done.');
        }

        $this->lock = $handle;
    }

    public function unlock(): void
    {
        if (is_resource($this->lock)) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
        }

        $this->lock = null;
    }

    /**
     * The result of a package brought in before, or null.
     *
     * @return array<string, mixed>|null
     */
    public function result(string $packageId): ?array
    {
        return $this->json(self::folder($packageId).'/result.json');
    }

    /**
     * Every package's result, by package id.
     *
     * @return array<string, array<string, mixed>>
     */
    public function results(): array
    {
        $results = [];

        foreach ($this->disk()->directories(self::ROOT.'/packages') as $folder) {
            $result = $this->json($folder.'/result.json');

            if ($result !== null) {
                $results[basename($folder)] = $result;
            }
        }

        return $results;
    }

    /**
     * The newest `made_at` among the other packages brought in, or null.
     */
    public function newestOther(string $packageId): ?string
    {
        $newest = null;

        foreach ($this->results() as $id => $result) {
            $made = $result['made_at'] ?? null;

            if ($id !== $packageId && is_string($made) && ($newest === null || $made > $newest)) {
                $newest = $made;
            }
        }

        return $newest;
    }

    /**
     * Which piece each number belonged to in the other packages brought
     * in: number => hidden ID, the newest package winning.
     *
     * @return array<string, string>
     */
    public function numbersBefore(string $packageId): array
    {
        $results = $this->results();
        unset($results[$packageId]);
        uasort($results, fn (array $a, array $b): int => strcmp((string) ($a['made_at'] ?? ''), (string) ($b['made_at'] ?? '')));
        $numbers = [];

        foreach (array_keys($results) as $id) {
            $catalog = $this->json(self::folder((string) $id).'/catalog.json');

            foreach ((array) ($catalog['pieces'] ?? []) as $piece) {
                if (is_array($piece) && is_string($piece['number'] ?? null) && is_string($piece['id'] ?? null)) {
                    $numbers[$piece['number']] = $piece['id'];
                }
            }
        }

        return $numbers;
    }

    /**
     * The record of the package that last made or changed a piece, or null
     * when none did.
     *
     * @return array{package: string, number: string, state: string, at: string, photos: list<array<string, string>>}|null
     */
    public function lastChange(string $pieceId): ?array
    {
        $last = null;

        foreach ($this->results() as $package => $result) {
            $entry = $result['pieces'][$pieceId] ?? null;
            $changed = is_array($entry) ? ($entry['changed'] ?? null) : null;

            if (! is_array($entry) || ! is_array($changed) || ! is_string($changed['at'] ?? null) || ! is_string($changed['state'] ?? null)) {
                continue;
            }

            if ($last === null || $changed['at'] > $last['at']) {
                $last = [
                    'package' => (string) $package,
                    'number' => (string) ($entry['number'] ?? ''),
                    'state' => $changed['state'],
                    'at' => $changed['at'],
                    'photos' => array_values(array_filter((array) ($changed['photos'] ?? []), is_array(...))),
                ];
            }
        }

        return $last;
    }

    /**
     * Keeps the package's `catalog.json` and opens its result for a run.
     * A package brought in again (the same contents: the caller checked)
     * keeps what its earlier runs recorded.
     */
    public function begin(Package $package, string $site): void
    {
        $folder = self::folder($package->id);
        $earlier = $this->result($package->id);

        if (! $this->disk()->exists($folder.'/catalog.json')) {
            $this->write($folder.'/catalog.json', $package->catalogJson);
        }

        $this->put($package->id, [
            'format' => self::RESULT_FORMAT,
            'version' => 1,
            'package' => $package->id,
            'catalog_sha256' => $package->catalogSha256,
            'made_at' => $package->madeAt,
            'practice' => $package->practice,
            'site' => $site,
            'runs' => (int) ($earlier['runs'] ?? 0) + 1,
            'started_at' => self::now(),
            'finished_at' => null,
            'pieces' => is_array($earlier['pieces'] ?? null) ? $earlier['pieces'] : [],
            'not_in_package' => [],
        ]);
    }

    /**
     * What happened to one piece in this run.
     *
     * @param  'complete'|'incomplete'|'left_alone'  $outcome
     * @param  list<array{number: string, id: string, why: string}>  $photos  The photos that are not there with their sizes.
     * @param  bool  $changed  Whether this package made the piece or made it match: its state is then remembered for atelier:publish.
     */
    public function piece(string $packageId, PackagePiece $piece, string $outcome, ?string $why, array $photos, bool $changed): void
    {
        $result = $this->result($packageId) ?? throw new RuntimeException('The package\'s result file is gone.');
        $earlier = $result['pieces'][$piece->id]['changed'] ?? null;
        $at = self::now();

        $result['pieces'][$piece->id] = [
            'number' => $piece->number,
            'outcome' => $outcome,
            'why' => $why,
            'photos' => $photos,
            'at' => $at,
            'changed' => $changed ? ['state' => $outcome, 'at' => $at, 'photos' => $photos] : $earlier,
        ];

        $this->put($packageId, $result);
    }

    /**
     * @param  list<array{id: string, number: string|null}>  $notInPackage  Pieces from earlier packages that this one does not have.
     */
    public function finish(string $packageId, array $notInPackage): void
    {
        $result = $this->result($packageId) ?? throw new RuntimeException('The package\'s result file is gone.');
        $result['finished_at'] = self::now();
        $result['not_in_package'] = $notInPackage;

        $this->put($packageId, $result);
    }

    public function resultPath(string $packageId): string
    {
        return $this->disk()->path(self::folder($packageId).'/result.json');
    }

    private static function folder(string $packageId): string
    {
        if (preg_match('/\A[0-9a-f]{32}\z/', $packageId) !== 1) {
            throw new RuntimeException('Not a package id.');
        }

        return self::ROOT.'/packages/'.$packageId;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function put(string $packageId, array $result): void
    {
        $this->write(self::folder($packageId).'/result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }

    /** Whole or not at all: written beside, then moved into place. */
    private function write(string $path, string $contents): void
    {
        $beside = $path.'.writing';

        if ($this->disk()->put($beside, $contents, 'private') !== true || ! $this->disk()->move($beside, $path)) {
            throw new RuntimeException('The site\'s private storage could not be written.');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function json(string $path): ?array
    {
        if (! $this->disk()->exists($path)) {
            return null;
        }

        $data = json_decode((string) $this->disk()->get($path), true);

        return is_array($data) ? $data : null;
    }

    private static function now(): string
    {
        return now()->utc()->format('Y-m-d\TH:i:s.u\Z');
    }
}
