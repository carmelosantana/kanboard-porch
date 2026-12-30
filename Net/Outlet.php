<?php

namespace Kanboard\Plugin\Porch\Net;

/**
 * The only way out while Porch answers. Until Porch has sent its answer, whatever anyone says is thrown away. After that,
 * nothing can be added: another plugin may have asked PHP to call it when the request ends.
 */
final class Outlet
{
    private static int $level = 0;
    private static bool $over = false;
    /** What our buffer lets through next, once. */
    private static string $body = '';
    /** @var ?array{status: int, headers: array<string, string>, body: string} */
    private static ?array $answer = null;

    /** From here on nothing gets out. Nobody can remove this buffer. */
    public static function hold(): void
    {
        if (self::$level === 0 || ob_get_level() < self::$level) { // PHP throws all buffers away when memory runs out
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

    /**
     * Sends the answer, headers and body, before this returns. When somebody's buffer is in the way, it says that the page
     * can't be shown: those headers leave now too, and our buffer lets the text through when PHP closes it.
     *
     * @param array{status: int, headers: array<string, string>, body: string} $answer
     */
    public static function send(array $answer): void
    {
        self::hold();
        if (self::$over) {
            return;
        }
        $free = self::clear();
        self::$over = true;
        if (!$free) {
            $answer = Door::broken();
            $answer['headers']['Content-Length'] = (string) strlen($answer['body']); // so what the other buffer adds is not part of it
        }
        [self::$answer, self::$body] = [$answer, $answer['body']];
        headers_sent() || self::head();
        if ($free) {
            echo ' '; // our buffer puts the body in its place
            ob_flush();
        } elseif (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        flush();
    }

    private static function pass(string $said, int $phase): string
    {
        if (!self::$over) {
            if (($phase & PHP_OUTPUT_HANDLER_FINAL) === 0) {
                return '';
            }
            headers_sent() || self::head(); // nobody got to answer

            return Door::broken()['body'];
        }
        [$body, self::$body] = [self::$body, ''];

        return $body;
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
