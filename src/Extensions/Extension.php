<?php

namespace Callcocam\Rastro\Extensions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * Something of this site's own that the support agent sees next to the chat:
 * a label and value (`info`) or a button to a page of this site (`link`).
 * The site decides, on click and with its own session, whether the action is
 * allowed; the central only shows what is declared here.
 */
interface Extension
{
    /**
     * Unique per site, e.g. `impersonate`.
     */
    public function key(): string;

    /**
     * Empty: nothing is shown for this user.
     *
     * @return list<ExtensionItem>
     */
    public function for(?Authenticatable $user, Request $request): array;
}
