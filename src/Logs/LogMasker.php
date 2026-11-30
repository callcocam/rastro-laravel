<?php

namespace Callcocam\Rastro\Logs;

use Callcocam\Rastro\Context\Sanitizer;

/**
 * What a log line may show the support agent. On top of the Sanitizer
 * (long digit runs, Bearer, sk-…): values under hidden keys, e-mails, URL
 * query strings, things that look like keys or tokens, `NAME=value` pairs
 * and the values of this server's sensitive environment variables.
 */
class LogMasker
{
    public const HIDDEN = Sanitizer::HIDDEN;

    /** Names of environment variables whose values are never shown. */
    protected const SENSITIVE_ENV = '/KEY|SECRET|TOKEN|PASS|PWD|AUTH|CREDENTIAL|PRIVATE|DSN|SALT|USERNAME|USER$|DATABASE_URL|REDIS_URL/i';

    /** @var list<string>|null */
    protected ?array $envValues = null;

    /**
     * @param  array<int, string>  $hiddenKeys
     */
    public function __construct(protected Sanitizer $sanitizer, protected array $hiddenKeys = []) {}

    public static function fromConfig(): self
    {
        return new self(Sanitizer::fromConfig(), (array) config('rastro.context.hidden_keys', []));
    }

    public function mask(string $text, int $maxLength = 2000): string
    {
        // Values of this server's sensitive environment variables, wherever they appear.
        foreach ($this->envValues() as $value) {
            $text = str_replace($value, self::HIDDEN, $text);
        }

        // .env-style pairs: DB_PASSWORD=secret, APP_KEY=base64:…
        $text = (string) preg_replace('/\b([A-Z][A-Z0-9_]{2,})=("[^"]*"|\'[^\']*\'|\S+)/', '$1='.self::HIDDEN, $text);

        // Before the hidden keys: `Authorization: Bearer x` must hide x, not "Bearer".
        $text = (string) preg_replace('/\b(Bearer|Basic|Token)\s+[A-Za-z0-9\-._~+\/]+=*/i', '$1 '.self::HIDDEN, $text);

        // Values under hidden keys: "password":"x", token=x, senha: x.
        if ($this->hiddenKeys !== []) {
            $keys = implode('|', array_map(fn (string $key) => preg_quote($key, '/'), $this->hiddenKeys));
            $text = (string) preg_replace(
                '/((?:"|\')?[\w-]*(?:'.$keys.')[\w-]*(?:"|\')?\s*(?:=>|[:=])\s*)("(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|[^\s,&;}\]]+)/i',
                '$1'.self::HIDDEN,
                $text,
            );
        }

        // Tokens and keys by their look.
        $text = (string) preg_replace('/\b(gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|xox[abprs]-[A-Za-z0-9-]{10,}|AKIA[0-9A-Z]{16}|AIza[0-9A-Za-z\-_]{30,}|rk_[A-Za-z0-9]{20,}|pk_[A-Za-z0-9]{20,})\b/', self::HIDDEN, $text);
        $text = (string) preg_replace('/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}/', self::HIDDEN, $text);
        $text = (string) preg_replace('/\bbase64:[A-Za-z0-9+\/=]{16,}/', self::HIDDEN, $text);
        $text = (string) preg_replace_callback('/(?<![\w\/\\\\.-])[A-Za-z0-9+_-]{40,}={0,2}(?![\w\/\\\\.-])/', fn (array $match) => preg_match('/\d/', $match[0]) === 1 && preg_match('/[A-Za-z]/', $match[0]) === 1 ? self::HIDDEN : $match[0], $text);

        // E-mails: the domain stays, it helps to tell customers apart.
        $text = (string) preg_replace('/[A-Za-z0-9._%+-]+@([A-Za-z0-9.-]+\.[A-Za-z]{2,})/', '***@$1', $text);

        // URL query strings.
        $text = (string) preg_replace('/(\bhttps?:\/\/[^\s?#"\'<>]+)\?[^\s#"\'<>]*/i', '$1?'.self::HIDDEN, $text);

        return $this->sanitizer->text($text, $maxLength);
    }

    /**
     * @return list<string>
     */
    protected function envValues(): array
    {
        if ($this->envValues !== null) {
            return $this->envValues;
        }

        $values = [];

        foreach ([...$_ENV, ...$_SERVER] as $name => $value) {
            if (is_string($name) && is_string($value) && strlen($value) >= 6 && preg_match(self::SENSITIVE_ENV, $name) === 1) {
                $values[$value] = true;
            }
        }

        $values = array_keys($values);
        usort($values, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $this->envValues = $values;
    }
}
