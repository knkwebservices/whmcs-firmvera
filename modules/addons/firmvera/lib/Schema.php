<?php
/**
 * Database tables used by the addon.
 *
 * mod_firmvera_queue  work waiting to be sent to FirmVera
 * mod_firmvera_map    what has been sent: external ID, FirmVera ID, payload hash
 * mod_firmvera_log    activity and error log (pruned after 30 days)
 * mod_firmvera_state  small key/value store (rate-limit pause, last run, lock)
 */

namespace FirmVera\Whmcs;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Schema
{
    public static function install()
    {
        $schema = Capsule::schema();

        if (!$schema->hasTable('mod_firmvera_queue')) {
            $schema->create('mod_firmvera_queue', function ($t) {
                $t->increments('id');
                $t->string('entity', 32);
                $t->unsignedInteger('local_id');
                $t->unsignedSmallInteger('priority')->default(50);
                $t->string('status', 16)->default('pending'); // pending, failed, needs_link
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->text('last_error')->nullable();
                $t->string('link_id', 80)->nullable();
                $t->unsignedInteger('available_at')->default(0);
                $t->unsignedInteger('created_at')->default(0);
                $t->unsignedInteger('updated_at')->default(0);
                $t->index(['status', 'available_at', 'priority']);
                $t->index(['entity', 'local_id']);
            });
        }

        if (!$schema->hasTable('mod_firmvera_map')) {
            $schema->create('mod_firmvera_map', function ($t) {
                $t->increments('id');
                $t->string('entity', 32);
                $t->unsignedInteger('local_id');
                $t->string('external_id', 128);
                $t->string('remote_id', 80)->nullable();
                $t->string('remote_state', 32)->nullable();
                $t->char('payload_hash', 40)->nullable();
                $t->unsignedInteger('parent_id')->default(0); // invoice ID for payments, credit and refunds
                $t->bigInteger('amount_cents')->default(0);
                $t->unsignedInteger('synced_at')->default(0);
                $t->unique(['entity', 'local_id']);
                $t->index(['parent_id', 'entity']);
            });
        }

        if (!$schema->hasTable('mod_firmvera_log')) {
            $schema->create('mod_firmvera_log', function ($t) {
                $t->increments('id');
                $t->string('level', 8);
                $t->string('entity', 32)->nullable();
                $t->unsignedInteger('local_id')->nullable();
                $t->text('message');
                $t->unsignedInteger('created_at');
                $t->index('created_at');
            });
        }

        if (!$schema->hasTable('mod_firmvera_state')) {
            $schema->create('mod_firmvera_state', function ($t) {
                $t->string('name', 64)->primary();
                $t->text('value')->nullable();
            });
        }
    }

    /** Remove everything the addon created. Only called when the admin ticks "Delete data on deactivate". */
    public static function uninstall()
    {
        $schema = Capsule::schema();
        foreach (['mod_firmvera_queue', 'mod_firmvera_map', 'mod_firmvera_log', 'mod_firmvera_state'] as $table) {
            $schema->dropIfExists($table);
        }
    }
}
