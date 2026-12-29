<?php

namespace Perfbase\Plugin\System\Perfbase\Lifecycle;

if (!function_exists(__NAMESPACE__ . '\\mt_rand')) {
    function mt_rand(): int
    {
        if (isset($GLOBALS['__perfbase_test_mt_rand'])) {
            return (int) $GLOBALS['__perfbase_test_mt_rand'];
        }

        return \mt_rand();
    }
}

if (!function_exists(__NAMESPACE__ . '\\mt_getrandmax')) {
    function mt_getrandmax(): int
    {
        if (isset($GLOBALS['__perfbase_test_mt_getrandmax'])) {
            return (int) $GLOBALS['__perfbase_test_mt_getrandmax'];
        }

        return \mt_getrandmax();
    }
}

namespace Perfbase\Plugin\System\Perfbase\Console;

// Stands in for the extension: the test double writes JSON. In the namespace of
// the caller, so that nothing global has to be declared.
if (!function_exists(__NAMESPACE__ . '\\perfbase_decode')) {
    /** A test can be an extension that cannot decode. */
    function function_exists(string $name): bool
    {
        return $name === 'perfbase_decode'
            ? empty($GLOBALS['__perfbase_test_no_decoder'])
            : \function_exists($name);
    }

    /** @return array<string, mixed>|false */
    function perfbase_decode(string $trace)
    {
        $decoded = json_decode($trace, true);

        return is_array($decoded) ? $decoded : false;
    }
}
