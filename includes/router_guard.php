<?php

if (!defined('NX_ROUTER_ESTATICOS_SERVIBLES')) {
    define('NX_ROUTER_ESTATICOS_SERVIBLES', [
        'css', 'js', 'mjs',
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'bmp',
        'woff2', 'woff', 'ttf', 'otf', 'eot',
        'mp3', 'wav', 'ogg',
    ]);
}

if (!function_exists('nx_router_estatico_servible')) {
    function nx_router_estatico_servible(string $requestPath): bool
    {
        $norm = strtolower('/' . ltrim(str_replace('\\', '/', $requestPath), '/'));
        $corte = strrpos($norm, '/');
        $base  = $corte === false ? $norm : substr($norm, $corte + 1);

        $punto = strrpos($base, '.');
        if ($punto === false || $punto === 0) {
            return false;
        }

        return in_array(substr($base, $punto + 1), NX_ROUTER_ESTATICOS_SERVIBLES, true);
    }
}

if (!function_exists('nx_router_path_bloqueada')) {
    function nx_router_path_bloqueada(string $requestPath): bool
    {
        $norm = '/' . ltrim(str_replace('\\', '/', $requestPath), '/');

        if (strpos($norm, '..') !== false) {
            return true;
        }

        if (strpos($norm, ':') !== false) {
            return true;
        }

        foreach (explode('/', $norm) as $seg) {
            if ($seg === '') {
                continue;
            }
            $ultimo = substr($seg, -1);
            if ($ultimo === '.' || $ultimo === ' ') {
                return true;
            }
        }

        return false;
    }
}
