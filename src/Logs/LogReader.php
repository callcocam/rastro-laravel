<?php

namespace Callcocam\Rastro\Logs;

use Carbon\CarbonInterface;
use Generator;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Reads this site's Laravel log for the support agent: from the end of the
 * file backwards (never the whole file in memory), only the files matched
 * by `rastro.logs.files` right inside storage/logs, in the standard Monolog
 * format with multi-line stack traces. Each entry comes back masked, with
 * only the project's own frames (no vendor/), paths relative to the project.
 */
class LogReader
{
    /** Monolog order. */
    public const LEVELS = ['debug' => 100, 'info' => 200, 'notice' => 250, 'warning' => 300, 'error' => 400, 'critical' => 500, 'alert' => 550, 'emergency' => 600];

    protected const HEADER = '/^\[(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:[+-]\d{2}:?\d{2}|Z)?)\] ([^\s.]+)\.([A-Z]+): (.*)$/s';

    protected const CHUNK = 65536;

    /** Longest line kept while reading; the rest of a huge line is dropped. */
    protected const MAX_LINE = 262144;

    /** Lines kept after an entry's first one (stack trace). */
    protected const MAX_ENTRY_LINES = 300;

    /**
     * @param  array<int, string>  $patterns
     */
    public function __construct(
        protected string $directory,
        protected array $patterns,
        protected LogMasker $masker,
        protected string $projectRoot,
        protected int $maxChars = 2000,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            directory: storage_path('logs'),
            patterns: array_values(array_filter((array) config('rastro.logs.files', ['laravel*.log']), 'is_string')),
            masker: LogMasker::fromConfig(),
            projectRoot: base_path(),
            maxChars: max(200, (int) config('rastro.logs.max_chars', 2000)),
        );
    }

    /**
     * The files to read, newest first. A pattern is a file name (wildcards
     * allowed), never a path: nothing outside storage/logs is read.
     *
     * @return list<string>
     */
    public function files(): array
    {
        $directory = realpath($this->directory);

        if ($directory === false) {
            return [];
        }

        $files = [];

        foreach ($this->patterns as $pattern) {
            if ($pattern === '' || str_contains($pattern, '/') || str_contains($pattern, '\\') || str_contains($pattern, '..')) {
                continue;
            }

            foreach (glob($directory.DIRECTORY_SEPARATOR.$pattern) ?: [] as $path) {
                $real = realpath($path);

                if ($real !== false && is_file($real) && is_readable($real) && dirname($real) === $directory) {
                    $files[$real] = (int) filemtime($real);
                }
            }
        }

        arsort($files);

        return array_keys($files);
    }

    /**
     * Newest first.
     *
     * @return list<array{at: string, level: string, message: string, exception: string|null, where: string|null, frames: list<string>, user_id: string|null}>
     */
    public function read(CarbonInterface $since, ?CarbonInterface $until = null, string $minLevel = 'warning', ?string $userId = null, int $max = 50): array
    {
        $minimum = self::LEVELS[strtolower($minLevel)] ?? self::LEVELS['warning'];
        $entries = [];

        foreach ($this->files() as $file) {
            if (filemtime($file) < $since->getTimestamp()) {
                continue;
            }

            foreach ($this->entries($file) as $lines) {
                $entry = $this->parse($lines);

                if ($entry === null) {
                    continue;
                }

                if ($entry['time']->lt($since)) {
                    break;
                }

                if (($until !== null && $entry['time']->gt($until))
                    || (self::LEVELS[$entry['level']] ?? 0) < $minimum
                    || ($userId !== null && $entry['user_id'] !== $userId)) {
                    continue;
                }

                unset($entry['time']);
                $entries[] = $entry;

                if (count($entries) >= $max) {
                    break 2;
                }
            }
        }

        return $entries;
    }

    /**
     * Each entry's lines (first line first), from the end of the file.
     *
     * @return Generator<int, list<string>>
     */
    protected function entries(string $file): Generator
    {
        $pending = [];

        foreach ($this->linesBackwards($file) as $line) {
            if (preg_match(self::HEADER, $line) === 1) {
                yield [$line, ...array_reverse($pending)];
                $pending = [];

                continue;
            }

            $pending[] = $line;

            if (count($pending) > self::MAX_ENTRY_LINES) {
                array_shift($pending);
            }
        }
    }

    /**
     * @return Generator<int, string>
     */
    protected function linesBackwards(string $file): Generator
    {
        $handle = @fopen($file, 'rb');

        if ($handle === false) {
            return;
        }

        try {
            fseek($handle, 0, SEEK_END);
            $position = (int) ftell($handle);
            $buffer = '';

            while ($position > 0) {
                $length = min(self::CHUNK, $position);
                $position -= $length;
                fseek($handle, $position);
                $buffer = fread($handle, $length).$buffer;

                $lines = explode("\n", $buffer);
                $buffer = (string) array_shift($lines);

                // A single line longer than MAX_LINE: keep its end only (it will be dropped).
                if (strlen($buffer) > self::MAX_LINE) {
                    $buffer = substr($buffer, -self::MAX_LINE);
                }

                for ($index = count($lines) - 1; $index >= 0; $index--) {
                    yield rtrim($lines[$index], "\r");
                }
            }

            if ($buffer !== '') {
                yield rtrim($buffer, "\r");
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  list<string>  $lines
     * @return array{at: string, time: CarbonInterface, level: string, message: string, exception: string|null, where: string|null, frames: list<string>, user_id: string|null}|null
     */
    protected function parse(array $lines): ?array
    {
        if (preg_match(self::HEADER, $lines[0], $header) !== 1) {
            return null;
        }

        try {
            $time = Carbon::parse($header[1]);
        } catch (Throwable) {
            return null;
        }

        $text = implode("\n", $lines);
        $level = strtolower($header[3]);

        // The message is what comes before the context ({…} […]) on the first line.
        $message = $header[4];
        $contextAt = strpos($message, ' {"');
        $message = $contextAt !== false
            ? substr($message, 0, $contextAt)
            : (string) preg_replace('/\s+(\{.*\}|\[.*\])\s+(\{.*\}|\[.*\])\s*$/', '', $message);

        $exception = null;
        $where = null;

        if (preg_match('/\[object\] \(([A-Za-z0-9_\\\\]+)\(code: [^)]*\): .*? at (\S+?):(\d+)\)/s', $text, $thrown) === 1) {
            $exception = str_replace('\\\\', '\\', $thrown[1]);
            $where = $this->projectPath($this->unescape($thrown[2]), $thrown[3]);
        }

        $frames = [];

        foreach ($lines as $line) {
            if (preg_match('/^#\d+ (\S+?)\((\d+)\): ([^(]*)/', $line, $frame) === 1 && ($path = $this->projectPath($this->unescape($frame[1]), $frame[2])) !== null) {
                $frames[] = $path.' '.trim(str_replace('\\\\', '\\', $frame[3])).'()';
            }

            if (count($frames) >= 20) {
                break;
            }
        }

        $where ??= $frames !== [] ? explode(' ', $frames[0])[0] : null;

        return [
            'at' => $time->toIso8601String(),
            'time' => $time,
            'level' => $level,
            'message' => $this->masker->mask(trim($message), $this->maxChars),
            'exception' => $exception,
            'where' => $where,
            'frames' => array_map(fn (string $frame) => $this->masker->mask($frame, 300), $frames),
            'user_id' => preg_match('/"userId":"?([A-Za-z0-9_-]{1,64})"?/', $text, $user) === 1 ? $user[1] : null,
        ];
    }

    protected function unescape(string $path): string
    {
        return str_replace(['\\/', '\\\\'], ['/', '\\'], $path);
    }

    /**
     * `file:line` relative to the project, or null outside it or in vendor/.
     */
    protected function projectPath(string $file, string $line): ?string
    {
        $root = rtrim($this->projectRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        if (! str_starts_with($file, $root)) {
            return null;
        }

        $relative = substr($file, strlen($root));

        if (str_starts_with($relative, 'vendor'.DIRECTORY_SEPARATOR) || str_contains($relative, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $relative.':'.$line;
    }
}
