<?php

namespace Kanboard\Plugin\Porch\Net;

/**
 * The only way out while Porch answers. Until Porch has sent its answer, whatever anyone says is thrown away, and a request
 * that ends without one says that the page can't be shown. After that, nothing can be added: another plugin may have
 * asked PHP to call it when the request ends.
 */
final class Outlet
{
    private static bool $sending = false;
    private static bool $sent = false;
    private static int $level = 0;
    /** @var ?array{status: int, headers: array<string, string>, body: string} */
    private static ?array $answer = null;

    /** From here on nothing gets out. Nobody can remove this buffer. */
    public static function hold(): void
    {
        if (self::$level === 0) {
            // A buffer below ours, such as PHP's own compression, would keep the headers back after we sent them.
            while (ob_get_level() > 0 && @ob_end_clean()) {
            }
            ob_start(self::pass(...), 0, PHP_OUTPUT_HANDLER_FLUSHABLE);
            self::$level = ob_get_level();
        }
        header_register_callback(self::head(...)); // PHP keeps only the last one, which may be another plugin's
    }

    /** Throws away what was said and the buffers that were opened. False when that does not work any more. */
    public static function clear(): bool
    {
        while (ob_get_level() > self::$level && @ob_end_clean()) {
        }
        self::hold();

        return self::$level === 1 && ob_get_level() === 1 && !headers_sent() && ob_flush();
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $answer */
    public static function send(array $answer): never
    {
        self::hold();
        if (!self::$sent && self::clear()) {
            self::$answer = $answer;
            self::$sending = true;
            self::head();
            echo $answer['body'];
            ob_flush();
            flush(); // now the headers are out too
        }
        exit;
    }

    private static function pass(string $said, int $phase): string
    {
        if (self::$sending) {
            [self::$sending, self::$sent] = [false, true];

            return $said;
        }
        if (self::$sent || ($phase & PHP_OUTPUT_HANDLER_FINAL) === 0) {
            return '';
        }
        headers_sent() || self::head();

        return Door::broken()['body'];
    }

    /** PHP calls this at the moment when headers leave, too. */
    private static function head(): void
    {
        $answer = self::$answer ?? Door::broken();
        header_remove();
        http_response_code($answer['status']);
        foreach ($answer['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
    }
}
