<?php

declare(strict_types=1);

namespace GuzzleHttp\Handler;

use GuzzleHttp\Psr7;
use Psr\Http\Message\UriInterface;

/**
 * @internal
 */
final class UriDiagnostic
{
    private function __construct()
    {
    }

    public static function redactInMessage(
        #[\SensitiveParameter]
        string $message,
        #[\SensitiveParameter]
        UriInterface $uri
    ): string {
        $string = (string) $uri;

        // PHP 8.5 and older quote the URL masked up to its first "@", which a
        // query can hold, and HTML-escaped when html_errors is on.
        $quoted = self::mask(\substr($string, 0, \strcspn($string, '#')));
        $bare = self::mask(\substr($string, 0, \strcspn($string, '?#')));
        $message = \str_replace([$quoted, self::escapeHtml($quoted)], [$bare, self::escapeHtml($bare)], $message);

        $message = Psr7\UriRedactor::redactUserInfoInString($message, $string);

        $query = $uri->getQuery();
        if ($query !== '') {
            $message = \str_replace('?'.$query, '', $message);
        }

        $fragment = $uri->getFragment();
        if ($fragment !== '') {
            $message = \str_replace('#'.$fragment, '', $message);
        }

        return Psr7\DiagnosticValue::escape($message);
    }

    /**
     * Returns a URL with the text before its first "@" masked as PHP masks it.
     */
    private static function mask(string $url): string
    {
        $start = \strpos($url, '://');
        if ($start === false) {
            return $url;
        }

        $start += 3;
        $at = \strpos($url, '@', $start);

        return $at === false ? $url : \substr($url, 0, $start).\str_repeat('.', \min(3, $at - $start)).\substr($url, $at);
    }

    /**
     * Returns a URL escaped as PHP escapes it under html_errors.
     */
    private static function escapeHtml(string $url): string
    {
        // Naming the charset keeps an unsupported default_charset from warning.
        return \htmlspecialchars($url, \ENT_COMPAT | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
