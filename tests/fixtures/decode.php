<?php

if (!function_exists('perfbase_decode')) {
    /**
     * Stands in for the extension's function: the test double writes JSON.
     *
     * @return array<string, mixed>|false
     */
    function perfbase_decode(string $trace)
    {
        $decoded = json_decode($trace, true);

        return is_array($decoded) ? $decoded : false;
    }
}
