## Rastro chat (callcocam/rastro-laravel)

- Where it goes: Inertia + Vue sites use `RastroWidget.vue` in the layout. Blade, Livewire, Inertia + React and any other Laravel site put `<x-rastro::widget />` once before `</body>` (the chat compiled with Vue inside, served by the package). Filament panels: `->plugin(\Callcocam\Rastro\Filament\RastroPlugin::make())`. Never copy `dist/rastro-widget.js` into the project.

- The support chat is `RastroWidget.vue`, from this package. To change how it looks, set the `--wsw-*` CSS variables in the site's own CSS (`:root` and `.dark`); never publish or edit the component, or the site stops getting the chat's updates and privacy fixes.
- Colors: the site's `--wsw-*` win over the color chosen in the company's Rastro panel ("Chat do site"), which wins over the defaults.
- Full guide, with every variable and a checklist: `vendor/callcocam/rastro-laravel/CUSTOMIZING.md`. Use the `rastro-widget-theme` skill when asked to style or theme the chat.

- Extensions (what the support agent sees of this site): a class implementing `Callcocam\Rastro\Extensions\Extension` (`key()` and `for(?Authenticatable $user, Request $request)` returning `ExtensionItem::info(...)` / `ExtensionItem::link(...)`), registered in `config('rastro.extensions')` or with `\Callcocam\Rastro\Rastro::extend(...)`. Links go only to this site's own pages; a link that acts (impersonate, delete) must open a confirmation page that checks login and permission, never act directly, and never carries tokens. No CPF, CNPJ, passwords or keys in values. Keep `for()` fast: it runs on every chat message. Manual: https://rastro.support/ajuda/mostrar-dados-do-seu-sistema
- Logs: `RASTRO_LOGS=true` lets the central read masked entries of `storage/logs` on demand, signed with a secret derived from `RASTRO_KEY`. Never put the `support/widget/logs` route behind auth.
