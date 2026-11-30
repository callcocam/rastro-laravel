<?php

use Callcocam\Rastro\Logs\LogReader;
use Callcocam\Rastro\Logs\LogSignature;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo(now()->setDateTime(2026, 11, 30, 12, 0, 0));
    File::ensureDirectoryExists(storage_path('logs'));
    File::delete(File::glob(storage_path('logs/*.log')));
});

afterEach(function () {
    File::delete(File::glob(storage_path('logs/*.log')));
});

function logLine(string $at, string $level, string $message, string $context = '[]'): string
{
    return "[{$at}] local.{$level}: {$message} {$context} []\n";
}

function exceptionEntry(string $at, int $userId): string
{
    $app = base_path('app/Http/Controllers/OrderController.php');
    $middleware = base_path('app/Http/Middleware/Audit.php');
    $vendor = base_path('vendor/laravel/framework/src/Illuminate/Routing/Controller.php');

    return "[{$at}] local.ERROR: Falha ao salvar o pedido {\"userId\":{$userId},\"exception\":\"[object] (RuntimeException(code: 0): Falha ao salvar o pedido at {$app}:42)\n"
        ."[stacktrace]\n"
        ."#0 {$vendor}(54): App\\\\Http\\\\Controllers\\\\OrderController->store(Object(Illuminate\\\\Http\\\\Request), 'maria@cliente.com')\n"
        ."#1 {$middleware}(10): App\\\\Http\\\\Middleware\\\\Audit->handle(Object(Illuminate\\\\Http\\\\Request))\n"
        ."#2 {main}\n"
        ."\"} []\n";
}

function writeLog(string $content, string $name = 'laravel.log'): void
{
    File::put(storage_path('logs/'.$name), $content);
}

function signedLogs($test, string $query = '', ?int $timestamp = null, ?string $signature = null)
{
    $timestamp ??= time();
    $path = '/support/widget/logs'.($query !== '' ? '?'.$query : '');
    $signature ??= LogSignature::sign(LogSignature::secret('central-key'), (string) $timestamp, $path);

    return $test->getJson($path, ['X-Rastro-Timestamp' => (string) $timestamp, 'X-Rastro-Signature' => $signature]);
}

it('answers only a request signed by the central, at most 60 seconds old', function () {
    writeLog(logLine('2026-11-30 11:00:00', 'ERROR', 'Falhou'));

    signedLogs($this)->assertOk()->assertJsonPath('entries.0.message', 'Falhou');
    signedLogs($this, signature: str_repeat('0', 64))->assertUnauthorized();
    signedLogs($this, timestamp: time() - 61)->assertUnauthorized();
    signedLogs($this, 'user_id=7', signature: LogSignature::sign(LogSignature::secret('central-key'), (string) time(), '/support/widget/logs'))->assertUnauthorized();
    $this->getJson('support/widget/logs')->assertUnauthorized();
});

it('keeps the entries from the minimum level, inside the window, newest first', function () {
    writeLog(
        logLine('2026-11-29 10:00:00', 'ERROR', 'Antiga demais')
        .logLine('2026-11-30 10:00:00', 'INFO', 'Só informação')
        .logLine('2026-11-30 10:30:00', 'WARNING', 'Aviso')
        .logLine('2026-11-30 11:00:00', 'ERROR', 'Erro'),
    );

    signedLogs($this)->assertOk()->assertJsonPath('entries.*.message', ['Erro', 'Aviso']);

    signedLogs($this, 'around='.urlencode('2026-11-30T10:10:00+00:00'))->assertJsonPath('entries.*.message', ['Aviso']);
});

it('filters by the user the exception was logged for, with only the project frames', function () {
    writeLog(exceptionEntry('2026-11-30 11:00:00', 7).exceptionEntry('2026-11-30 11:05:00', 8));

    $entry = signedLogs($this, 'user_id=7')->assertOk()->assertJsonCount(1, 'entries')->json('entries.0');

    expect($entry['user_id'])->toBe('7')
        ->and($entry['exception'])->toBe('RuntimeException')
        ->and($entry['where'])->toBe('app/Http/Controllers/OrderController.php:42')
        ->and($entry['frames'])->toBe(['app/Http/Middleware/Audit.php:10 App\Http\Middleware\Audit->handle()'])
        ->and(json_encode($entry))->not->toContain('vendor/')->not->toContain('maria@');
});

it('masks what must not reach the agent', function (string $message, string $hidden, string $kept) {
    writeLog(logLine('2026-11-30 11:00:00', 'ERROR', $message));

    $shown = signedLogs($this)->json('entries.0.message');

    expect($shown)->not->toContain($hidden)->toContain($kept);
})->with([
    'hidden key' => ['Login falhou password=segredo123 para o usuário', 'segredo123', 'password='],
    'e-mail' => ['Convite para maria.silva@cliente.com.br falhou', 'maria.silva', '@cliente.com.br'],
    'CPF' => ['CPF 123.456.789-09 inválido', '123.456.789', 'inválido'],
    'card' => ['Cartão 4111 1111 1111 1111 recusado', '4111 1111', 'recusado'],
    'bearer' => ['Header Authorization: Bearer abc.def.ghi recusado', 'abc.def.ghi', 'recusado'],
    'url query' => ['GET https://api.test/v1/pedidos?token=abc123&cpf=1 falhou', 'abc123', 'https://api.test/v1/pedidos?'],
    'openai key' => ['Chave sk-proj-AAAABBBBCCCCDDDD1234 inválida', 'sk-proj-AAAABBBB', 'inválida'],
    'github token' => ['Token ghp_ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 vazou', 'ghp_ABCDEF', 'vazou'],
    'long base64' => ['Payload QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVoxMjM0NTY3ODk= estranho', 'QUJDREVGR0hJ', 'estranho'],
    '.env line' => ['Config lida: DB_PASSWORD=supersecreta APP_DEBUG=true', 'supersecreta', 'DB_PASSWORD='],
]);

it('never shows the value of a sensitive environment variable', function () {
    $_ENV['STRIPE_SECRET'] = 'valor-do-ambiente-xyz';
    writeLog(logLine('2026-11-30 11:00:00', 'ERROR', 'Falhou com valor-do-ambiente-xyz no meio'));

    try {
        expect(signedLogs($this)->json('entries.0.message'))->not->toContain('valor-do-ambiente-xyz');
    } finally {
        unset($_ENV['STRIPE_SECRET']);
    }
});

it('reads only files right inside storage/logs', function () {
    writeLog(logLine('2026-11-30 11:00:00', 'ERROR', 'Dentro'));
    File::put(base_path('fora.log'), logLine('2026-11-30 11:00:00', 'ERROR', 'Fora'));

    try {
        foreach (['../fora.log', '../*.log', base_path('fora.log'), '/etc/*'] as $pattern) {
            config()->set('rastro.logs.files', [$pattern]);
            expect(LogReader::fromConfig()->files())->toBe([]);
        }

        config()->set('rastro.logs.files', ['laravel*.log']);
        expect(LogReader::fromConfig()->files())->toBe([realpath(storage_path('logs/laravel.log'))]);
    } finally {
        File::delete(base_path('fora.log'));
    }
});

it('reads a big file from the end without loading it in memory', function () {
    $handle = fopen(storage_path('logs/laravel.log'), 'wb');
    $filler = logLine('2026-11-30 09:00:00', 'ERROR', str_repeat('linha antiga ', 40));

    for ($index = 0; $index < 60000; $index++) {
        fwrite($handle, $filler);
    }

    fwrite($handle, logLine('2026-11-30 11:59:00', 'ERROR', 'A mais nova'));
    fclose($handle);

    expect(filesize(storage_path('logs/laravel.log')))->toBeGreaterThan(30_000_000);

    $before = memory_get_usage();
    $entries = LogReader::fromConfig()->read(now()->subHours(24), max: 3);
    $used = memory_get_peak_usage() - $before;

    expect($entries[0]['message'])->toBe('A mais nova')
        ->and($entries)->toHaveCount(3)
        ->and($used)->toBeLessThan(10_000_000);
});

it('tells the central where the log is, only when it is on', function () {
    $this->withoutMiddleware(VerifyCsrfToken::class);
    Http::fake(['central.test/*' => Http::response(['id' => '01jz0000000000000000000000', 'token' => 't', 'status' => 'open', 'messages' => []], 201)]);

    $this->actingAs(new GenericUser(['id' => 7, 'name' => 'Maria']))
        ->postJson('support/widget/conversations', ['name' => 'Maria', 'message' => 'Oi'])->assertCreated();

    Http::assertSent(fn (ClientRequest $request) => $request['logs_url'] === 'http://localhost/support/widget/logs');

    config()->set('rastro.logs.enabled', false);
    Http::fake(['central.test/*' => Http::response(['id' => '01jz0000000000000000000000', 'token' => 't', 'status' => 'open', 'messages' => []], 201)]);

    $this->postJson('support/widget/conversations', ['name' => 'Maria', 'message' => 'Oi'])->assertCreated();

    Http::assertSent(fn (ClientRequest $request) => $request['logs_url'] === null);
});
