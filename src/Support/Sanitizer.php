<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Input sanitisation utilities.
 *
 * Why does a chat app need this?
 * The application processes user-submitted text. Any string that enters the system —
 * username, group name, message — must be stripped of characters that
 * could be used for:
 *
 *  - Null-byte injection  (\x00) — truncates strings in C-layer functions
 *  - Log injection        (\x0A/\x0D mid-field) — forges log lines
 *  - Terminal escape seqs (\x1B[...]) — can overwrite terminal output
 *  - ANSI control chars   (\x01-\x1F except tab/LF/CR)
 *
 * This does NOT replace HTML escaping (done at the client layer) and does
 * NOT normalise Unicode (use intl for that if needed).
 */
class Sanitizer
{
    /**
     * Strip ASCII control characters from a string.
     *
     * Characters preserved (safe whitespace):
     *   \x09  horizontal tab
     *   \x0A  line feed  (newline — valid in message bodies)
     *   \x0D  carriage return
     *
     * Characters removed:
     *   \x00-\x08  NUL, SOH, STX, ETX, EOT, ENQ, ACK, BEL, BS
     *   \x0B       vertical tab
     *   \x0C       form feed
     *   \x0E-\x1F  SO through US (device control, escape sequences, etc.)
     *   \x7F       DEL
     */
    public static function stripControlChars(string $input): string
    {
        // The /u flag treats the string as UTF-8 so multi-byte characters
        // (e.g. emoji, CJK) are matched as single code points, not split bytes.
        $result = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $input);

        // preg_replace only returns null on regex error — which can't happen
        // with a hardcoded pattern. Asserting here makes static analysis happy.
        return $result ?? $input;
    }

    /**
     * Sanitise a single-line field (username, group name).
     * Same as stripControlChars but also removes newlines, since a username
     * or group name should never span multiple lines.
     */
    public static function stripControlCharsForLine(string $input): string
    {
        $result = preg_replace('/[\x00-\x1F\x7F]/u', '', $input);
        return $result ?? $input;
    }
}
