<?php

namespace App\Logging;

use App\Enums\SystemEventLevel;
use App\Models\SystemEvent;
use Illuminate\Support\Str;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

class DatabaseLogHandler extends AbstractProcessingHandler
{
    private static bool $writing = false;

    public function __construct(int|string|Level $level = Level::Info, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
    }

    protected function write(LogRecord $record): void
    {
        if (self::$writing || $this->isIdeLspNoise($record)) {
            return;
        }

        self::$writing = true;

        try {
            $context = [...$record->extra, ...$record->context];
            $component = $this->resolveComponent($context);
            $exception = $this->extractException($context);
            $cleanContext = $this->sanitizeContext($context);

            SystemEvent::query()->create([
                'level' => SystemEventLevel::fromMonolog($record->level),
                'component' => Str::limit($component, 120, ''),
                'message' => $record->message,
                'context' => $cleanContext,
                'exception' => $exception,
                'created_at' => $record->datetime,
            ]);
        } catch (Throwable) {
        } finally {
            self::$writing = false;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveComponent(array &$context): string
    {
        if (isset($context['component']) && is_string($context['component']) && trim($context['component']) !== '') {
            $component = trim($context['component']);
            unset($context['component']);

            return $component;
        }

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20) as $frame) {
            $class = $frame['class'] ?? null;

            if (! is_string($class)) {
                continue;
            }

            if (Str::startsWith($class, 'App\\') && ! Str::startsWith($class, 'App\\Logging\\')) {
                return class_basename($class);
            }
        }

        if (isset($context['exception']) && $context['exception'] instanceof Throwable) {
            return class_basename($context['exception']);
        }

        return 'Application';
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function extractException(array &$context): ?string
    {
        if (! isset($context['exception'])) {
            return null;
        }

        $raw = $context['exception'];
        unset($context['exception']);

        if ($raw instanceof Throwable) {
            return $raw::class.': '.$raw->getMessage()."\n".$raw->getTraceAsString();
        }

        return is_string($raw) ? $raw : null;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    private function sanitizeContext(array $context): ?array
    {
        if ($context === []) {
            return null;
        }

        $encoded = json_encode($context, JSON_PARTIAL_OUTPUT_ON_ERROR);

        if ($encoded === false) {
            return null;
        }

        $decoded = json_decode($encoded, true);

        return is_array($decoded) && $decoded !== [] ? $decoded : null;
    }

    private function isIdeLspNoise(LogRecord $record): bool
    {
        // The VS Code Laravel extension runs temporary scripts under storage/framework/lsp-*.php that boot the app.
        if (Str::contains((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''), '/storage/framework/lsp-')) {
            return true;
        }

        $exception = $record->context['exception'] ?? null;

        return $exception instanceof Throwable
            && Str::contains($exception->getFile().$exception->getTraceAsString(), '/storage/framework/lsp-');
    }
}
