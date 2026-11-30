# Rastro para Laravel

O chat de suporte do seu site. A pessoa pergunta sem sair da tela e o suporte recebe junto o que ela fez (telas, erros de validação, falhas), sem dados sensíveis.

## Estender o que o atendente vê

Cada sistema tem recursos próprios. Uma **extensão** mostra ao atendente, ao lado do chat, dados e ações do seu sistema para o usuário que está conversando:

| Tipo | O atendente vê | Exemplo |
|---|---|---|
| `info` | Rótulo e valor | "Empresa: Cooasgo", "Plano: Pro" |
| `link` | Botão que abre uma página **do seu sistema** em nova aba | "Entrar como este usuário" |

O Rastro só **mostra**. Quem decide se a ação é permitida é sempre o seu sistema, no clique, com a sessão de quem clicou. O Rastro nunca recebe senha, token de sessão ou poder de entrar no seu sistema.

### Exemplo: entrar como o usuário (impersonation)

```php
namespace App\Rastro;

use Callcocam\Rastro\Extensions\Extension;
use Callcocam\Rastro\Extensions\ExtensionItem;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

class ImpersonateExtension implements Extension
{
    public function key(): string
    {
        return 'impersonate';
    }

    public function for(?Authenticatable $user, Request $request): array
    {
        $tenant = tenant();

        if ($user === null || $tenant === null) {
            return []; // vazio: nada aparece para o atendente
        }

        return [
            ExtensionItem::info('Empresa', $tenant->name, 'building'),
            // Uma tela SUA, que pede login e confirmação. Nunca um link que já faz a ação.
            ExtensionItem::link('Entrar como este usuário', route('landlord.rastro.impersonate', [$tenant, $user->getAuthIdentifier()]), 'log-in'),
        ];
    }
}
```

Registre de um dos dois jeitos:

```php
// config/rastro.php
'extensions' => [App\Rastro\ImpersonateExtension::class],

// ou no AppServiceProvider::boot()
\Callcocam\Rastro\Rastro::extend(\App\Rastro\ImpersonateExtension::class);
```

Regras:

- As extensões são calculadas no servidor a cada mensagem do chat, para o usuário logado. Nada vem do navegador.
- Uma extensão que dá erro é ignorada (e vai para o log com `report()`). O chat nunca cai por causa dela.
- No máximo 10 itens; rótulo até 60 caracteres e valor até 200; ícone é uma palavra (`a-z`, `0-9`, `-`).
- O `url` do `link` é um caminho do próprio site (`/landlord/...`, vira absoluto) ou `https://` no domínio do site, no domínio do `APP_URL` ou num subdomínio deles. Outros endereços são descartados.
