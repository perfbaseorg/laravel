<?php

namespace Perfbase\Laravel\Support;

/**
 * A trace, as perfbase_decode() returns it, in lines that a person can read.
 */
class TraceText
{
    /**
     * @param array<string, mixed> $trace
     * @return iterable<string>
     */
    public static function lines(array $trace): iterable
    {
        $spans = $trace['spans'] ?? [];
        unset($trace['spans']);

        yield from self::entries($trace, 0);

        foreach (is_array($spans) ? $spans : [] as $span => $nodes) {
            yield '';
            yield 'calls of "' . self::clean($span) . '":';
            foreach (is_array($nodes) ? $nodes : [] as $node) {
                if (is_array($node)) {
                    yield from self::node($node);
                }
            }
        }
    }

    /**
     * @param array<array-key, mixed> $node
     * @return iterable<string>
     */
    private static function node(array $node): iterable
    {
        $depth = is_int($node['depth'] ?? null) ? $node['depth'] + 1 : 1;
        $line = self::clean($node['name'] ?? '');

        if (is_int($node['callCount'] ?? null) && is_int($node['totalWallTime'] ?? null)) {
            $line .= sprintf('  %d x  %.3f ms', $node['callCount'], $node['totalWallTime'] / 1000);
        }
        yield str_repeat('  ', $depth) . $line;

        foreach (['callSite', 'details', 'numbers'] as $part) {
            if (is_array($node[$part] ?? null)) {
                yield from self::entries($node[$part], $depth + 2);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $entries
     * @return iterable<string>
     */
    private static function entries(array $entries, int $depth): iterable
    {
        foreach ($entries as $key => $value) {
            $line = str_repeat('  ', $depth) . self::clean($key) . ':';

            if (!is_array($value)) {
                yield $line . ' ' . self::clean($value);
            } elseif (count(array_filter($value, 'is_array')) === 0 && isset($value[0])) {
                yield $line . ' ' . implode(', ', array_map([self::class, 'clean'], $value));
            } else {
                yield $line;
                yield from self::entries($value, $depth + 1);
            }
        }
    }

    /**
     * What is in a trace must not steer the terminal.
     *
     * @param mixed $value
     */
    private static function clean($value): string
    {
        if (!is_scalar($value)) {
            return 'none';
        }
        $text = is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value;

        return preg_replace('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', ' ', $text) ?? '';
    }
}
