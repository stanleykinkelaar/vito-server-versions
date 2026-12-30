<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The newest patch and the end of life of each release line, from endoflife.date.
 *
 * The version checks refresh it in the background at most once a day and pages only read the saved file, so a
 * slow or unreachable endoflife.date never slows Vito down. Requests contain product names and nothing else.
 */
final class Upstream
{
    public const string URL = 'https://endoflife.date/api/v1/products/';

    private const string FILE = 'server-versions/upstream.json';

    private const array PRODUCTS = [
        'PHP' => 'php',
        'Node' => 'nodejs',
        'MySQL' => 'mysql',
        'Ubuntu' => 'ubuntu',
        'Debian' => 'debian',
    ];

    /**
     * @param  array<string, array<string, array{latest: ?string, eol: ?string}>>  $products
     */
    private function __construct(private readonly array $products) {}

    public static function load(): self
    {
        $saved = json_decode((string) Storage::disk('local')->get(self::FILE), true);

        return new self(is_array($saved) ? $saved : []);
    }

    /**
     * Products are fetched one by one, so one that fails keeps its previous data.
     */
    public static function refresh(): void
    {
        if (! Cache::add('server-versions:upstream-read', true, 72000)) {
            return;
        }

        $products = self::load()->products;

        foreach (self::PRODUCTS as $name => $product) {
            try {
                $releases = Http::timeout(15)->get(self::URL.$product.'/')->throw()->json('result.releases');
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            foreach (is_array($releases) ? $releases : [] as $release) {
                $products[$name][(string) $release['name']] = [
                    'latest' => $release['latest']['name'] ?? null,
                    'eol' => $release['eolFrom'] ?? null,
                ];
            }
        }

        Storage::disk('local')->put(self::FILE, (string) json_encode($products, JSON_PRETTY_PRINT));
    }

    /**
     * PHP that comes from the distribution itself keeps its version number while fixes are backported to it, so
     * php.net's newest patch and end of life say nothing about it.
     *
     * @param  array{minor: string, version: ?string, cli: ?string, fpm: ?string, fpm_status: ?string}  $php
     */
    public function php(array $php): ?Lifecycle
    {
        $package = $php['fpm'] ?? $php['cli'];

        return $package !== null && ! str_contains($package, 'sury.org') ? null : $this->find('PHP', $php['minor']);
    }

    public function software(string $name, string $version): ?Lifecycle
    {
        // MySQL from the distribution, for the same reason as PHP above.
        return preg_match('/ubuntu|deb\d/', $version) === 1 ? null : $this->find($name, self::line($name, $version));
    }

    public function os(?string $os): ?Lifecycle
    {
        return match (true) {
            preg_match('/^Ubuntu (\d+\.\d+)/', (string) $os, $match) === 1 => $this->find('Ubuntu', $match[1]),
            preg_match('/^Debian\D*(\d+)/', (string) $os, $match) === 1 => $this->find('Debian', $match[1]),
            default => null,
        };
    }

    /**
     * The release line a version belongs to: 22 for Node v22.11.0, 8.4 for MySQL 8.4.3.
     */
    public static function line(string $name, string $version): string
    {
        return implode('.', array_slice(explode('.', ltrim($version, 'v')), 0, $name === 'Node' ? 1 : 2));
    }

    private function find(string $name, string $line): ?Lifecycle
    {
        $release = $this->products[$name][$line] ?? null;

        return $release === null ? null : new Lifecycle(
            $release['latest'],
            $release['eol'] === null ? null : CarbonImmutable::parse($release['eol'], 'UTC'),
        );
    }
}
