<?php

declare(strict_types=1);

namespace DatabaseExample;

use InvalidArgumentException;
use Obscuretone\Database\Binary;

/**
 * Parse the trial's documented placeholder subset once. This only numbers
 * value slots. It cannot decide whether the SQL is safe or authorized.
 */
final readonly class Sql
{
    private function __construct(
        public string $positional,
        public string $postgres,
        private array $slots,
        private bool $named,
    ) {
    }

    public static function parse(string $sql, string $dialect): self
    {
        $sql = trim($sql, " \t\n\r");
        if ($sql === '' || str_contains($sql, "\0") || !preg_match('//u', $sql)) {
            throw new InvalidArgumentException('Expected one nonempty SQL statement in UTF-8.');
        }
        $plain = $native = '';
        $slots = [];
        $named = null;
        $from = 0;
        $length = strlen($sql);
        for ($i = 0; $i < $length; ++$i) {
            $char = $sql[$i];
            $pair = substr($sql, $i, 2);
            if ($char === "'" || $char === '"' || ($dialect === 'mysql' && $char === '`')) {
                $i = self::quotedEnd($sql, $i, $char === ($dialect === 'mysql' ? '`' : '"'));
                continue;
            }
            if ($pair === '--') {
                if ($dialect === 'mysql' && !preg_match('/\s/', $sql[$i + 2] ?? ' ')) {
                    throw new InvalidArgumentException('MySQL line comments require whitespace.');
                }
                $i += strcspn($sql, "\n\r", $i);
                continue;
            }
            if ($pair === '/*') {
                if ($dialect === 'mysql' && ($sql[$i + 2] ?? '') === '!') {
                    throw new InvalidArgumentException('Executable comments are outside the trial subset.');
                }
                $end = strpos($sql, '*/', $i + 2);
                if ($end === false || str_contains(substr($sql, $i + 2, $end - $i - 2), '/*')) {
                    throw new InvalidArgumentException('Unterminated or nested SQL comment.');
                }
                $i = $end + 1;
                continue;
            }
            if ($pair === '::') {
                ++$i;
                continue;
            }
            if ($char === ';' && $i !== $length - 1) {
                throw new InvalidArgumentException('Pass one statement per call.');
            }
            if (str_contains('@$[`', $char) || $pair === '??' || ($char === '#' && $dialect === 'mysql')) {
                throw new InvalidArgumentException('Unsupported SQL quoting or marker syntax.');
            }
            if ($char !== '?' && $char !== ':') {
                continue;
            }

            $identifier = $char === ':';
            if ($named !== null && $named !== $identifier) {
                throw new InvalidArgumentException('Use either named or positional parameters.');
            }
            $named = $identifier;
            $piece = substr($sql, $from, $i - $from);
            if ($named) {
                if (!preg_match('/\G:([A-Za-z_][A-Za-z_0-9]*)/', $sql, $match, 0, $i)) {
                    throw new InvalidArgumentException('Expected a parameter name after the colon.');
                }
                $slots[] = $match[1];
                $i += strlen($match[1]);
            } else {
                if (preg_match('/[0-9]/', $sql[$i + 1] ?? '')) {
                    throw new InvalidArgumentException('Numbered markers are outside the trial subset.');
                }
                $slots[] = count($slots);
            }
            $plain .= $piece . '?';
            $native .= $piece . '$' . count($slots);
            $from = $i + 1;
        }
        $tail = substr($sql, $from);
        return new self($plain . $tail, $native . $tail, $slots, $named ?? false);
    }

    private static function quotedEnd(string $sql, int $start, bool $identifier): int
    {
        $quote = $sql[$start];
        for ($i = $start + 1; $i < strlen($sql); ++$i) {
            if (!$identifier && $sql[$i] === '\\') {
                throw new InvalidArgumentException('Use bound values instead of backslash-escaped SQL.');
            }
            if ($sql[$i] === $quote) {
                if (($sql[$i + 1] ?? null) !== $quote) {
                    return $i;
                }
                ++$i;
            }
        }
        throw new InvalidArgumentException('Unterminated quoted SQL.');
    }

    /** @return list<null|bool|int|float|string|Binary> */
    public function values(array $parameters): array
    {
        $keys = array_fill_keys($this->slots, true);
        if ((!$this->named && !array_is_list($parameters))
            || count($keys) !== count($parameters) || array_diff_key($keys, $parameters)) {
            throw new InvalidArgumentException('The parameter keys do not match this statement.');
        }
        $values = [];
        foreach ($this->slots as $slot) {
            $value = $parameters[$slot];
            if (is_string($value) && (str_contains($value, "\0") || !preg_match('//u', $value))) {
                throw new InvalidArgumentException('Wrap binary data in Binary.');
            }
            if ((is_float($value) && !is_finite($value))
                || ($value !== null && !is_scalar($value) && !$value instanceof Binary)) {
                throw new InvalidArgumentException('Unsupported parameter value.');
            }
            $values[] = $value;
        }
        return $values;
    }
}
