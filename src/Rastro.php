<?php

namespace Callcocam\Rastro;

use Callcocam\Rastro\Extensions\Extension;
use Callcocam\Rastro\Extensions\ExtensionRegistry;

/**
 * Entry point for the site's code, e.g. in `AppServiceProvider::boot()`:
 * `Rastro::extend(ImpersonateExtension::class)`.
 */
class Rastro
{
    /**
     * @param  class-string<Extension>|Extension  $extension
     */
    public static function extend(string|Extension $extension): void
    {
        app(ExtensionRegistry::class)->extend($extension);
    }
}
