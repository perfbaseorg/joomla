<?php

namespace Perfbase\Plugin\System\Perfbase\Tests\Helpers;

use Joomla\Database\DatabaseFactory;
use Joomla\Database\DatabaseInterface;
use Joomla\Http\Http;
use Joomla\Http\Transport\Curl;

/**
 * The databases and the HTTP client the buffer tests use: Joomla's framework
 * packages, or the stand-ins of joomla_framework.php. SQLite always; for MySQL and PostgreSQL set PERFBASE_TEST_MYSQL_HOST
 * / PERFBASE_TEST_PGSQL_HOST (database, user and password `perfbase`).
 */
class Backends
{
    /**
     * @return array<string, mixed>|null Null when no such server is given
     */
    public static function options(string $backend, string $directory): ?array
    {
        if ($backend === 'sqlite') {
            return ['driver' => 'sqlite', 'database' => $directory . '/buffer.sqlite', 'prefix' => 'jos_'];
        }

        $host = getenv('PERFBASE_TEST_' . strtoupper($backend) . '_HOST');
        // `pdomysql` is Joomla's second MySQL driver, on the same server.
        $host = $host ?: ($backend === 'pdomysql' ? getenv('PERFBASE_TEST_MYSQL_HOST') : '');

        return $host ? [
            'driver' => ['mysql' => 'mysqli', 'pdomysql' => 'mysql', 'pgsql' => 'pgsql'][$backend],
            'host' => $host,
            'user' => 'perfbase',
            'password' => 'perfbase',
            'database' => 'perfbase',
            'prefix' => 'jos_',
        ] : null;
    }

    /** @param array<string, mixed> $options */
    public static function driver(array $options): DatabaseInterface
    {
        $driver = (new DatabaseFactory())->getDriver($options['driver'], $options);

        if ($options['driver'] === 'sqlite') {
            $driver->setQuery('PRAGMA busy_timeout = 60000')->execute();
        }

        return $driver;
    }

    /** An empty table, made with the SQL the plugin installs. */
    public static function createTable(DatabaseInterface $db): void
    {
        $db->setQuery('DROP TABLE IF EXISTS #__perfbase_traces')->execute();
        $type = $db->getServerType();

        if ($type !== 'mysql' && $type !== 'postgresql') {
            // Joomla itself does not run on SQLite, so there is no install file for it.
            $db->setQuery(
                'CREATE TABLE #__perfbase_traces ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "uuid" TEXT, "payload" TEXT,'
                . ' "extension_version" TEXT, "wire_version" INTEGER, "created_at" TEXT, "size" INTEGER,'
                . ' "claim" TEXT, "claimed_until" INTEGER)'
            )->execute();

            return;
        }

        $sql = (string) file_get_contents(dirname(__DIR__, 2) . "/sql/install.$type.utf8.sql");
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $db->setQuery($statement)->execute();
        }
    }

    /**
     * Joomla's HTTP client with its cURL transport, as the CMS builds it.
     *
     * @param array<string, mixed> $options
     */
    public static function http(array $options): Http
    {
        return class_exists(Curl::class) ? new Http($options, new Curl($options)) : new Http($options);
    }
}
