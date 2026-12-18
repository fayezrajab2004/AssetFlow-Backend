<?php

namespace Tests\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use RuntimeException;
use Throwable;

final class IsolatedMariaDb
{
    public static function connection(Application $app): Connection
    {
        $config = $app['config'];
        $settings = $config->get('database.connections.mysql');
        $profile = getenv('LOCALAPPDATA');
        $directory = $profile === false ? false : realpath($profile.'/AssetFlow/Backend/mariadb-3307');

        if (! $app->environment('testing')
            || $app->configurationIsCached()
            || $directory === false
            || $config->get('database.default') !== 'mysql'
            || ($settings['driver'] ?? null) !== 'mysql'
            || ($settings['host'] ?? null) !== '127.0.0.1'
            || (string) ($settings['port'] ?? '') !== '3307'
            || ($settings['database'] ?? null) !== 'assetflow_test'
            || ($settings['username'] ?? null) !== 'assetflow_test'
            || ! empty($settings['url'])
            || ! empty($settings['unix_socket'])
            || ! empty($settings['prefix'])
            || isset($settings['read'])
            || isset($settings['write'])) {
            throw new RuntimeException('Inventory concurrency tests require the isolated assetflow_test connection on port 3307.');
        }

        try {
            $connection = $app['db']->connection('mysql');
            $server = $connection->selectOne('select database() as db_name, @@port as port, @@datadir as datadir, current_user() as account, version() as version', [], false);
        } catch (Throwable) {
            throw new RuntimeException('Could not verify the isolated MariaDB connection.');
        }

        $datadir = realpath($server->datadir);
        if ($server->db_name !== 'assetflow_test'
            || (int) $server->port !== 3307
            || $server->account !== 'assetflow_test@127.0.0.1'
            || ! str_contains($server->version, 'MariaDB')
            || $datadir === false
            || strcasecmp($datadir, $directory) !== 0) {
            throw new RuntimeException('The MariaDB server did not match the isolated test instance.');
        }

        return $connection;
    }
}
