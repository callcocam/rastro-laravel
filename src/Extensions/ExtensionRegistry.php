<?php

namespace Callcocam\Rastro\Extensions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/**
 * The site's extensions (from `rastro.extensions` and `Rastro::extend()`),
 * worked out for the user in the chat. An extension that fails is reported
 * and skipped: it never takes the chat down.
 */
class ExtensionRegistry
{
    public const MAX_ITEMS = 10;

    public const MAX_LABEL = 60;

    public const MAX_VALUE = 200;

    /**
     * @var list<class-string<Extension>|Extension>
     */
    protected array $extensions = [];

    /**
     * @param  class-string<Extension>|Extension  $extension
     */
    public function extend(string|Extension $extension): void
    {
        $this->extensions[] = $extension;
    }

    /**
     * @return list<class-string<Extension>|Extension>
     */
    public function registered(): array
    {
        /** @var list<class-string<Extension>|Extension> $fromConfig */
        $fromConfig = array_values((array) config('rastro.extensions', []));

        $registered = [];

        foreach ([...$fromConfig, ...$this->extensions] as $extension) {
            if (! in_array($extension, $registered, true)) {
                $registered[] = $extension;
            }
        }

        return $registered;
    }

    /**
     * @return list<array{key: string, type: string, label: string, value?: string, url?: string, icon?: string}>
     */
    public function for(?Authenticatable $user, Request $request): array
    {
        $items = [];

        foreach ($this->registered() as $extension) {
            try {
                $extension = is_string($extension) ? app($extension) : $extension;

                if (! $extension instanceof Extension) {
                    continue;
                }

                $key = Str::limit($extension->key(), self::MAX_LABEL, '');

                /** @var array<mixed> $declared the site's code may return anything */
                $declared = $extension->for($user, $request);

                foreach ($declared as $item) {
                    if ($item instanceof ExtensionItem && ($clean = $this->clean($key, $item, $request)) !== null) {
                        $items[] = $clean;
                    }
                }
            } catch (Throwable $exception) {
                report($exception);
            }

            if (count($items) >= self::MAX_ITEMS) {
                break;
            }
        }

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    /**
     * @return array{key: string, type: string, label: string, value?: string, url?: string, icon?: string}|null
     */
    protected function clean(string $key, ExtensionItem $item, Request $request): ?array
    {
        $label = $this->short($item->label, self::MAX_LABEL);

        if ($label === '') {
            return null;
        }

        $clean = ['key' => $key, 'type' => $item->type, 'label' => $label];

        if ($item->type === ExtensionItem::INFO) {
            $value = $this->short((string) $item->value, self::MAX_VALUE);

            if ($value === '') {
                return null;
            }

            $clean['value'] = $value;
        } elseif ($item->type === ExtensionItem::LINK) {
            $url = $this->url((string) $item->url, $request);

            if ($url === null) {
                return null;
            }

            $clean['url'] = $url;
        } else {
            return null;
        }

        if ($item->icon !== null && preg_match('/^[a-z0-9-]{1,30}$/', $item->icon) === 1) {
            $clean['icon'] = $item->icon;
        }

        return $clean;
    }

    protected function short(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));

        return Str::limit($text, $max);
    }

    /**
     * Only this site: a path becomes absolute here; an absolute URL must be
     * on this host, the app's host or one of their subdomains, and `https://`
     * unless this site itself is served over http.
     */
    protected function url(string $url, Request $request): ?string
    {
        $url = trim($url);

        if ($url === '' || str_starts_with($url, '//')) {
            return null;
        }

        if (str_starts_with($url, '/')) {
            return rtrim($request->getSchemeAndHttpHost(), '/').$url;
        }

        $parts = parse_url($url);

        // `http://` only when this site itself is on http (a local environment).
        $schemes = $request->isSecure() ? ['https'] : ['https', 'http'];

        if ($parts === false || ! in_array($parts['scheme'] ?? '', $schemes, true) || empty($parts['host']) || isset($parts['user'])) {
            return null;
        }

        $host = Str::lower($parts['host']);

        foreach ($this->allowedHosts($request) as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return Str::limit($url, 2000, '');
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    protected function allowedHosts(Request $request): array
    {
        return array_values(array_unique(array_filter([
            Str::lower($request->getHost()),
            Str::lower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
        ])));
    }
}
