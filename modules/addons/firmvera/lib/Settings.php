<?php
/**
 * Reads the addon's settings from tbladdonmodules and holds the
 * small runtime state (rate-limit pause, last run) in mod_firmvera_state.
 */

namespace FirmVera\Whmcs;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Settings
{
    private static $cache = null;

    public static function all()
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $rows = Capsule::table('tbladdonmodules')->where('module', 'firmvera')->pluck('value', 'setting');
        $settings = [];
        foreach ($rows as $k => $v) {
            $settings[$k] = $v;
        }
        self::$cache = $settings;
        return $settings;
    }

    public static function get($key, $default = '')
    {
        $all = self::all();
        return array_key_exists($key, $all) && $all[$key] !== null ? $all[$key] : $default;
    }

    /** WHMCS checkbox settings are stored as "on" or "". */
    public static function enabled($key)
    {
        $v = self::get($key, '');
        return $v === 'on' || $v === '1' || $v === 'yes';
    }

    public static function apiKey()
    {
        $raw = (string) self::get('api_key', '');
        if ($raw === '') {
            return '';
        }
        // Password fields may be stored encrypted depending on the WHMCS version.
        if (function_exists('decrypt')) {
            $dec = decrypt($raw);
            if (is_string($dec) && $dec !== '' && preg_match('/^[\x21-\x7E]+$/', $dec)) {
                return $dec;
            }
        }
        return $raw;
    }

    public static function prefix()
    {
        $p = strtolower(trim((string) self::get('id_prefix', 'whmcs')));
        $p = preg_replace('/[^a-z0-9_.:@-]/', '', $p);
        return $p !== '' ? $p : 'whmcs';
    }

    public static function api()
    {
        return new Api(self::get('workspace_host', ''), self::apiKey());
    }

    // Runtime state ---------------------------------------------------------

    public static function state($key, $default = null)
    {
        $v = Capsule::table('mod_firmvera_state')->where('name', $key)->value('value');
        return $v === null ? $default : $v;
    }

    public static function setState($key, $value)
    {
        $exists = Capsule::table('mod_firmvera_state')->where('name', $key)->exists();
        if ($exists) {
            Capsule::table('mod_firmvera_state')->where('name', $key)->update(['value' => (string) $value]);
        } else {
            Capsule::table('mod_firmvera_state')->insert(['name' => $key, 'value' => (string) $value]);
        }
    }

    public static function clearCache()
    {
        self::$cache = null;
    }
}
