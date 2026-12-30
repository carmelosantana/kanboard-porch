<?php

namespace Kanboard\Plugin\Porch\Net;

/**
 * The only way out while Porch answers. Until Porch has sent its answer, whatever anyone says is thrown away. After that,
 * nothing can be added: another plugin may have asked PHP to call it when the request ends.
 *
 * After a fatal error PHP calls those in the order they asked, so one may come before anything of ours. But before that, PHP
 * shows the error. That is when the refusal leaves: our buffer gets PHP's words at once and sends the refusal in their place.
 * When memory runs out, PHP drops all buffers and runs no more code of ours. Then its words go out themselves, with the
 * headers that are set at that moment. So those are the refusal's all along, and so is what PHP puts before its words.
 */
final class Outlet
{
    private const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
    /** Without these a fatal error would not come to our buffer, or not in time. A server can forbid to change them. */
    private const SETTINGS = ['display_errors' => '1', 'html_errors' => '0', 'ignore_repeated_errors' => '0', 'error_append_string' => ''];
    private static int $level = 0;
    private static bool $over = false;
    /** What our buffer lets through next, once. */
    private static string $body = '';
    /** @var ?array{status: int, headers: array<string, string>, body: string} */
    private static ?array $answer = null;

    /**
     * From here on nothing gets out. Nobody can remove this buffer. Again after somebody else had a turn.
     *
     * @return list<string> settings that the server does not let us change; then a fatal error could still let others answer
     */
    public static function hold(): array
    {
        if (self::$level === 0 || ob_get_level() < self::$level) { // PHP throws all buffers away when memory runs out
            // A buffer below ours, such as PHP's own compression, would keep the headers back after we sent them.
            while (ob_get_level() > 0 && @ob_end_clean()) {
            }
            ob_start(self::pass(...), 1, PHP_OUTPUT_HANDLER_FLUSHABLE);
            self::$level = ob_get_level();
        }
        if (self::$over) {
            return [];
        }
        $locked = self::set();
        headers_sent() || self::head();
        header_register_callback(self::head(...)); // PHP keeps only the last one, which may be another plugin's

        return $locked;
    }

    /** What hold() would say, for an administrator's page. Leaves all as it was. @return list<string> */
    public static function locked(): array
    {
        $before = array_map(ini_get(...), array_combine($names = [...array_keys(self::SETTINGS), 'error_prepend_string', 'error_reporting'], $names));
        $locked = self::set();
        foreach ($before as $name => $value) {
            ini_set($name, (string) $value);
        }

        return $locked;
    }

    /** @return list<string> what did not change */
    private static function set(): array
    {
        $locked = [];
        foreach (self::SETTINGS + ['error_prepend_string' => Door::broken()['body']] as $name => $value) {
            ini_set($name, $value);
            $is = (string) ini_get($name);
            $is === $value || ($value === '0' && in_array(strtolower($is), ['', 'off', 'no', 'false'], true)) || ($value === '1' && in_array(strtolower($is), ['on', 'yes', 'true'], true)) || $locked[] = $name;
        }
        error_reporting(error_reporting() | self::FATAL);
        (error_reporting() & self::FATAL) === self::FATAL || $locked[] = 'error_reporting';

        return $locked;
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
        self::$answer = $answer = $free ? $answer : self::refusal();
        self::$body = $answer['body'];
        headers_sent() || self::head();
        if ($free) {
            echo ' '; // our buffer puts the body in its place
            ob_flush();
        } elseif (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        flush();
        ini_set('display_errors', '0'); // the answer is complete
    }

    /** Whether PHP is showing the error that ends this request. */
    public static function dying(): bool
    {
        return ((error_get_last()['type'] ?? 0) & self::FATAL) !== 0;
    }

    /** Other errors only go to the log, as ever: shown, they would be a part of the page. */
    public static function note(int $type, string $what, string $file, int $line): bool
    {
        if (($type & self::FATAL) !== 0) {
            return false;
        }
        (error_reporting() & $type) !== 0 && error_log('PHP: ' . $what . ' in ' . $file . ' on line ' . $line);

        return true;
    }

    private static function pass(string $said, int $phase): string
    {
        if (!self::$over) {
            $dying = self::dying();
            if (!$dying && ($phase & PHP_OUTPUT_HANDLER_FINAL) === 0) {
                return '';
            }
            self::$over = true;
            self::$body = Door::broken()['body'];
            if (!headers_sent()) {
                self::head();
                header_register_callback(self::head(...));
            }
            $dying && flush();
        }
        [$body, self::$body] = [self::$body, ''];

        return $body;
    }

    /** With its length, so that what anybody adds is not a part of it. */
    private static function refusal(): array
    {
        $answer = Door::broken();
        $answer['headers']['Content-Length'] = (string) strlen($answer['body']);

        return $answer;
    }

    /** PHP calls this at the moment when headers leave, too. */
    private static function head(): void
    {
        $answer = self::$answer ?? self::refusal();
        header_remove();
        http_response_code($answer['status']);
        foreach ($answer['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
    }
}
