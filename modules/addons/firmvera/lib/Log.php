<?php

namespace FirmVera\Whmcs;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Log
{
    public static function info($message, $entity = null, $localId = null)
    {
        self::write('info', $message, $entity, $localId);
    }

    public static function error($message, $entity = null, $localId = null)
    {
        self::write('error', $message, $entity, $localId);
    }

    public static function debug($message, $entity = null, $localId = null)
    {
        if (Settings::enabled('debug_log')) {
            self::write('debug', $message, $entity, $localId);
        }
    }

    private static function write($level, $message, $entity, $localId)
    {
        try {
            Capsule::table('mod_firmvera_log')->insert([
                'level' => $level,
                'entity' => $entity,
                'local_id' => $localId,
                'message' => mb_substr((string) $message, 0, 4000),
                'created_at' => time(),
            ]);
        } catch (\Throwable $e) {
            // Logging must never break a WHMCS page.
        }
    }

    public static function prune($days = 30)
    {
        Capsule::table('mod_firmvera_log')->where('created_at', '<', time() - $days * 86400)->delete();
    }
}
