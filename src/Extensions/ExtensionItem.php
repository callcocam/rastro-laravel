<?php

namespace Callcocam\Rastro\Extensions;

/**
 * One line of an extension: `info` shows `label: value`, `link` shows a
 * button with `label` that opens `url` (this site) in a new tab.
 */
final readonly class ExtensionItem
{
    public const INFO = 'info';

    public const LINK = 'link';

    public function __construct(
        public string $type,
        public string $label,
        public ?string $value = null,
        public ?string $url = null,
        public ?string $icon = null,
    ) {}

    public static function info(string $label, string $value, ?string $icon = null): self
    {
        return new self(self::INFO, $label, value: $value, icon: $icon);
    }

    public static function link(string $label, string $url, ?string $icon = null): self
    {
        return new self(self::LINK, $label, url: $url, icon: $icon);
    }
}
