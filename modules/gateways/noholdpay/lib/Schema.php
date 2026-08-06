<?php
/**
 * Module-owned tables.
 *
 * Gateway modules have no activation hook - WHMCS documents _activate only for
 * addon modules, and the one shipped gateway that defines it defines it as a
 * no-op. They also cannot register a cron hook. So creation is lazy and
 * idempotent, and is attempted from each of the two entry points that exist: the
 * invoice page once the buyer asks to pay, and the callback.
 *
 * A plain hasTable guard is NOT sufficient on its own. Against a table created by
 * an earlier version of this module it returns true and the create is skipped, so
 * an index added in a later version would never exist on any upgraded install -
 * silently removing the duplicate-credit guard on exactly the installs that have
 * been running longest. Version the schema and refuse to settle when the current
 * shape cannot be confirmed.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

class NoHoldPaySchema
{
    const VERSION = 1;

    const PAYMENTS = 'mod_noholdpay_payments';
    const EVENTS   = 'mod_noholdpay_events';
    const STATE    = 'mod_noholdpay_state';

    /** Deduplication rows older than this are dropped. */
    const EVENT_RETENTION_DAYS = 90;

    private static $verified = null;

    public static function ensure()
    {
        try {
            if (!Capsule::schema()->hasTable(self::STATE)) {
                Capsule::schema()->create(self::STATE, function ($table) {
                    $table->string('k', 64)->primary();
                    $table->text('v');
                });
            }

            if (!Capsule::schema()->hasTable(self::PAYMENTS)) {
                Capsule::schema()->create(self::PAYMENTS, function ($table) {
                    $table->integer('whmcs_invoice_id');
                    $table->string('payment_id', 191);
                    $table->string('order_id', 191);
                    // Money is carried as a string end to end. A DECIMAL column
                    // would round-trip through a PHP float on read.
                    $table->string('quoted_amount', 64);
                    $table->string('quoted_currency', 8);
                    $table->string('mode', 8);
                    $table->text('checkout_url');
                    $table->string('status', 32)->default('');
                    $table->dateTime('expires_at')->nullable();
                    $table->dateTime('applied_at')->nullable();
                    $table->string('applied_amount', 64)->nullable();
                    $table->dateTime('date_added');

                    // payment_id alone is the primary key, and it is the
                    // duplicate-credit guard. A composite key over the invoice id
                    // as well would be 768 bytes under utf8mb4, one byte past the
                    // 767-byte limit older InnoDB row formats still enforce, so
                    // the create would simply fail on those installs.
                    $table->primary('payment_id');
                    $table->index(array('whmcs_invoice_id', 'date_added'), 'idx_noholdpay_added');
                });
            }

            if (!Capsule::schema()->hasTable(self::EVENTS)) {
                Capsule::schema()->create(self::EVENTS, function ($table) {
                    $table->string('event_id', 191)->primary();
                    $table->string('event', 64)->default('');
                    $table->integer('invoice_id')->default(0);
                    $table->dateTime('date_added');
                    $table->index('date_added', 'idx_noholdpay_event_added');
                });
            }

            self::$verified = null;
            self::setState('schema_version', (string) self::VERSION);

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Is the schema in the exact shape this version of the module needs?
     *
     * The uniqueness of payment_id is checked directly rather than by trusting the
     * recorded version, because the failure this guards against is precisely a
     * create that was skipped: on an install upgraded from an earlier version,
     * hasTable() returns true and the new definition is never applied. Illuminate
     * at the version WHMCS bundles has no hasIndex(), so the catalogue is queried.
     */
    public static function isCurrent()
    {
        if (self::$verified !== null) {
            return self::$verified;
        }

        try {
            foreach (array(self::PAYMENTS, self::EVENTS, self::STATE) as $table) {
                if (!Capsule::schema()->hasTable($table)) {
                    return self::$verified = false;
                }
            }

            $rows = Capsule::select(
                'SELECT COUNT(*) AS hits FROM information_schema.STATISTICS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
                . ' AND INDEX_NAME = ? AND COLUMN_NAME = ?',
                array(self::PAYMENTS, 'PRIMARY', 'payment_id')
            );

            $hits = 0;
            if (isset($rows[0])) {
                $row  = (array) $rows[0];
                $hits = isset($row['hits']) ? (int) $row['hits'] : 0;
            }

            return self::$verified = ($hits > 0);
        } catch (\Throwable $e) {
            // Includes the case where the database user cannot see
            // information_schema. Unverifiable is treated as not current, so the
            // caller refuses to settle rather than settling unguarded.
            return self::$verified = false;
        }
    }

    /**
     * Ensure once, then confirm. Never settles on a schema whose duplicate-credit
     * guard cannot be proven present - the caller answers a retryable status so
     * the delivery survives until an admin loads a page and the create succeeds.
     */
    public static function assertCurrent()
    {
        if (self::isCurrent()) {
            return true;
        }

        self::ensure();
        self::$verified = null;

        return self::isCurrent();
    }

    public static function getState($key, $fallback = null)
    {
        try {
            $value = Capsule::table(self::STATE)->where('k', $key)->value('v');

            return ($value === null) ? $fallback : $value;
        } catch (\Throwable $e) {
            return $fallback;
        }
    }

    public static function setState($key, $value)
    {
        try {
            $existing = Capsule::table(self::STATE)->where('k', $key)->first();
            if ($existing) {
                Capsule::table(self::STATE)->where('k', $key)->update(array('v' => (string) $value));
            } else {
                Capsule::table(self::STATE)->insert(array('k' => $key, 'v' => (string) $value));
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Advisory lock name for one invoice.
     *
     * GET_LOCK names are scoped to the MySQL SERVER, not to a database. Hosting
     * providers commonly run several WHMCS installs against one database server,
     * which is exactly this module's audience, so an unqualified name would make
     * one store's invoice 42 block another store's invoice 42. MySQL's own manual
     * prescribes qualifying the name with the database.
     */
    public static function lockName($invoiceId)
    {
        $database = '';
        try {
            $database = (string) Capsule::connection()->getDatabaseName();
        } catch (\Throwable $e) {
            $database = '';
        }

        $name = 'nhp.' . $database . '.' . (int) $invoiceId;

        // MySQL rejects a lock name longer than 64 characters outright.
        if (strlen($name) > 64) {
            $name = 'nhp.' . substr(md5($database), 0, 16) . '.' . (int) $invoiceId;
        }

        return $name;
    }
}
