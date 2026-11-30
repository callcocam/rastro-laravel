<?php

use Callcocam\Rastro\Extensions\Extension;
use Callcocam\Rastro\Extensions\ExtensionItem;
use Callcocam\Rastro\Rastro;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class CompanyExtension implements Extension
{
    public function key(): string
    {
        return 'company';
    }

    public function for(?Authenticatable $user, Request $request): array
    {
        if ($user === null) {
            return [];
        }

        return [
            ExtensionItem::info('Empresa', 'Cooasgo', 'building'),
            ExtensionItem::link('Entrar como este usuário', '/landlord/entrar-como/'.$user->getAuthIdentifier()),
        ];
    }
}

class BrokenExtension implements Extension
{
    public function key(): string
    {
        return 'broken';
    }

    public function for(?Authenticatable $user, Request $request): array
    {
        throw new RuntimeException('boom');
    }
}

beforeEach(function () {
    $this->withoutMiddleware(VerifyCsrfToken::class);
    Http::fake(['central.test/*' => Http::response(['id' => '01jz0000000000000000000000', 'token' => 't', 'status' => 'open', 'messages' => []], 201)]);
});

function sentExtensions(): array
{
    $extensions = null;

    Http::assertSent(function (ClientRequest $request) use (&$extensions) {
        $extensions = $request['extensions'];

        return true;
    });

    return $extensions;
}

function askAsMaria($test): void
{
    $test->actingAs(new GenericUser(['id' => 7, 'name' => 'Maria']))
        ->postJson('support/widget/conversations', ['name' => 'Maria', 'message' => 'Oi'])
        ->assertCreated();
}

it('sends the extensions registered in the config for the logged-in user', function () {
    config()->set('rastro.extensions', [CompanyExtension::class]);

    askAsMaria($this);

    expect(sentExtensions())->toBe([
        ['key' => 'company', 'type' => 'info', 'label' => 'Empresa', 'value' => 'Cooasgo', 'icon' => 'building'],
        ['key' => 'company', 'type' => 'link', 'label' => 'Entrar como este usuário', 'url' => 'http://localhost/landlord/entrar-como/7'],
    ]);
});

it('sends the extensions registered with Rastro::extend', function () {
    Rastro::extend(CompanyExtension::class);

    askAsMaria($this);

    expect(sentExtensions())->toHaveCount(2);
});

it('sends nothing when the extension has nothing for this user', function () {
    Rastro::extend(CompanyExtension::class);

    $this->postJson('support/widget/conversations', ['name' => 'Visitante', 'message' => 'Oi'])->assertCreated();

    expect(sentExtensions())->toBe([]);
});

it('skips an extension that fails and still sends the chat', function () {
    Rastro::extend(BrokenExtension::class);
    Rastro::extend(CompanyExtension::class);

    askAsMaria($this);

    expect(sentExtensions())->toHaveCount(2);
});

it('does not take extensions from the browser', function () {
    $this->postJson('support/widget/conversations', ['message' => 'Oi', 'extensions' => [['type' => 'link', 'label' => 'x', 'url' => 'https://evil.test']]])
        ->assertCreated();

    expect(sentExtensions())->toBe([]);
});

it('keeps links on this site only', function (string $url, ?string $expected) {
    config()->set('app.url', 'https://plannerate.test');
    Rastro::extend(new class($url) implements Extension
    {
        public function __construct(private string $url) {}

        public function key(): string
        {
            return 'link';
        }

        public function for(?Authenticatable $user, Request $request): array
        {
            return [ExtensionItem::link('Abrir', $this->url)];
        }
    });

    askAsMaria($this);

    expect(array_column(sentExtensions(), 'url'))->toBe($expected === null ? [] : [$expected]);
})->with([
    'same app host' => ['https://plannerate.test/landlord', 'https://plannerate.test/landlord'],
    'subdomain of the app' => ['https://cooasgo.plannerate.test/x', 'https://cooasgo.plannerate.test/x'],
    'other domain' => ['https://evil.test/x', null],
    'look-alike domain' => ['https://evilplannerate.test/x', null],
    'plain http (site on http, local)' => ['http://plannerate.test/x', 'http://plannerate.test/x'],
    'protocol-relative' => ['//evil.test/x', null],
    'javascript' => ['javascript:alert(1)', null],
]);

it('limits the number of items and the length of the texts', function () {
    Rastro::extend(new class implements Extension
    {
        public function key(): string
        {
            return 'many';
        }

        public function for(?Authenticatable $user, Request $request): array
        {
            return array_fill(0, 15, ExtensionItem::info(str_repeat('r', 100), str_repeat('v', 300), 'Not An Icon!'));
        }
    });

    askAsMaria($this);

    $extensions = sentExtensions();

    expect($extensions)->toHaveCount(10)
        ->and(mb_strlen($extensions[0]['label']))->toBeLessThanOrEqual(63)
        ->and(mb_strlen($extensions[0]['value']))->toBeLessThanOrEqual(203)
        ->and($extensions[0])->not->toHaveKey('icon');
});

it('refuses plain http links when the site is on https', function () {
    config()->set('app.url', 'https://plannerate.test');
    Rastro::extend(new class implements Extension
    {
        public function key(): string
        {
            return 'link';
        }

        public function for(?Authenticatable $user, Request $request): array
        {
            return [ExtensionItem::link('Abrir', 'http://plannerate.test/x'), ExtensionItem::link('Seguro', 'https://plannerate.test/y')];
        }
    });

    $this->actingAs(new GenericUser(['id' => 7, 'name' => 'Maria']))
        ->postJson('https://plannerate.test/support/widget/conversations', ['name' => 'Maria', 'message' => 'Oi'])
        ->assertCreated();

    expect(array_column(sentExtensions(), 'url'))->toBe(['https://plannerate.test/y']);
});
