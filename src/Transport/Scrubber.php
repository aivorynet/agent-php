<?php

declare(strict_types=1);

namespace AIVory\Monitor\Transport;

/**
 * Removes secrets before data leaves the process.
 */
final class Scrubber
{
    private const HIDDEN = '[hidden]';

    private const SECRET_NAME = '/pass(word|wd|phrase)?$|pwd|secret|token|api_?key|access_?key|private_?key|credential|authorization|cookie|session_?id|dsn$|connection_?string/i';

    private const SECRET_TEXT = [
        // user:password@host in a URL
        '#(\b[a-z][a-z0-9+.-]*://[^\s:/@]*:)[^\s@/]+(@)#i' => '${1}[hidden]${2}',
        '#\b(bearer|basic)\s+[A-Za-z0-9._~+/=-]{8,}#i' => '${1} [hidden]',
        '#\b((?:password|passwd|pwd|secret|token|api_?key)["\']?\s*[=:]\s*["\']?)[^\s"\'&,;}]+#i' => '${1}[hidden]',
        '#\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*#' => self::HIDDEN,
        '#\b(?:sk|pk|rk|ghp|gho|ghs|glpat|xox[abpr]|aiv_mon|AKIA)[-_]?[A-Za-z0-9_-]{12,}#' => self::HIDDEN,
        '#-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]*?(?:-----END [A-Z ]*PRIVATE KEY-----|$)#' => self::HIDDEN,
    ];

    /**
     * A copy of the payload without secrets. The data of the host does not change.
     *
     * @param array<mixed> $payload
     * @return array<mixed>
     */
    public static function scrubPayload(array $payload): array
    {
        $json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $plain = $json === false ? null : json_decode($json, true);

        return is_array($plain) ? self::scrub($plain) : [];
    }

    public static function scrubText(string $text): string
    {
        return preg_replace(array_keys(self::SECRET_TEXT), array_values(self::SECRET_TEXT), $text) ?? self::HIDDEN;
    }

    private static function scrub(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::scrubText($value);
        }
        if (!is_array($value)) {
            return $value;
        }

        // A captured variable: ['name' => 'password', 'type' => 'string', 'value' => '...']
        $name = $value['name'] ?? null;
        if (is_string($name) && array_key_exists('value', $value) && preg_match(self::SECRET_NAME, $name)) {
            return ['name' => $name, 'type' => $value['type'] ?? null, 'value' => self::HIDDEN];
        }

        $result = [];
        foreach ($value as $key => $item) {
            $secret = $item !== null && preg_match(self::SECRET_NAME, (string) $key);
            $result[$key] = $secret ? self::HIDDEN : self::scrub($item);
        }

        return $result;
    }
}
