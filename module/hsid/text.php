<?php
declare(strict_types=1);

use HScript\Template\View;

/** Standalone confirmations use the same catalogs and overrides as the native forms. */
function hsIdText(string $key): string
{
    $name = 'hsid.'.$key;
    $value = View::_t($name);
    return $value === $name ? View::_t($name, [], 'en') : $value;
}

function hsIdHtml(string $key): string
{
    return htmlspecialchars(hsIdText($key), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
