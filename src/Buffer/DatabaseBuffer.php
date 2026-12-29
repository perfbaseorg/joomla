<?php

namespace Perfbase\Plugin\System\Perfbase\Buffer;

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;

/**
 * One row per trace. Every step is a single statement: no transaction and no
 * lock is held while a trace is sent.
 */
class DatabaseBuffer extends TraceBuffer
{
    public const TABLE = '#__perfbase_traces';

    /** How much payload is fetched at once: MySQL holds a whole result in memory. */
    private const FETCH_BYTES = 2097152;

    private DatabaseInterface $db;

    /** Set while a trace is stored inside a PostgreSQL transaction of the application. */
    private ?\PDO $transaction = null;

    public function __construct(DatabaseInterface $db, float $maxMegabytes, ?object $cache, callable $log)
    {
        parent::__construct($maxMegabytes, $cache, $log);
        $this->db = $db;
    }

    /**
     * On PostgreSQL a failed statement spoils the application's transaction,
     * and Joomla then takes the connection for lost and opens a new one, which
     * throws the transaction away. So inside a transaction the statements go to
     * PDO itself, behind a savepoint.
     */
    protected function isolated(\Closure $store): void
    {
        $connection = $this->db->getServerType() === 'postgresql' ? $this->connection() : null;

        if (!$connection instanceof \PDO || !$connection->inTransaction()) {
            $store();
            return;
        }

        $connection->exec('SAVEPOINT perfbase');
        $this->transaction = $connection;

        try {
            $store();
        } catch (\Throwable $e) {
            $connection->exec('ROLLBACK TO SAVEPOINT perfbase');
            throw $e;
        } finally {
            $this->transaction = null;
            $connection->exec('RELEASE SAVEPOINT perfbase');
        }
    }

    /** @return mixed A PDO object or a mysqli one; Joomla declares it as a resource. */
    private function connection()
    {
        $this->db->connect();

        return $this->db->getConnection();
    }

    protected function write(array $header, string $payload): void
    {
        // Text, because a MySQL BLOB holds only 64 kB and PostgreSQL returns streams.
        $encoded = base64_encode($payload);
        $size = strlen($payload);
        $columns = ['uuid', 'payload', 'extension_version', 'wire_version', 'created_at', 'size'];

        if ($this->transaction !== null) {
            $statement = $this->transaction->prepare(sprintf(
                'INSERT INTO %s (%s) VALUES (?, ?, ?, ?, ?, ?)',
                $this->db->replacePrefix($this->table()),
                implode(', ', $columns)
            ));
            $statement->execute([$header['id'], $encoded, $header['v'], $header['w'], $header['t'], $size]);
            return;
        }

        $query = $this->query()
            ->insert($this->table())
            ->columns($this->db->quoteName($columns))
            ->values(':uuid, :payload, :version, :wire, :created, :size')
            ->bind(':uuid', $header['id'])
            ->bind(':payload', $encoded)
            ->bind(':version', $header['v'])
            ->bind(':wire', $header['w'], ParameterType::INTEGER)
            ->bind(':created', $header['t'])
            ->bind(':size', $size, ParameterType::INTEGER);

        $this->db->setQuery($query)->execute();
    }

    public function count(): int
    {
        return (int) $this->db->setQuery($this->query()->select('COUNT(*)')->from($this->table()))->loadResult();
    }

    public function bytes(): int
    {
        $sum = 'SELECT SUM(' . $this->name('size') . ') FROM ';

        if ($this->transaction !== null) {
            $statement = $this->transaction->query($sum . $this->db->replacePrefix($this->table()));

            return $statement === false ? 0 : (int) $statement->fetchColumn();
        }

        return (int) $this->db->setQuery($sum . $this->table())->loadResult();
    }

    public function newest(): ?string
    {
        $query = $this->query()
            ->select($this->db->quoteName('payload'))
            ->from($this->table())
            ->order($this->name('created_at') . ' DESC, ' . $this->name('id') . ' DESC');
        $payload = $this->db->setQuery($query, 0, 1)->loadResult();

        // What is not base64 comes out empty, which does not decode.
        return $payload === null ? null : (string) base64_decode((string) $payload, true);
    }

    public function claim(string $token): ?array
    {
        $now = time();
        $query = $this->query()
            ->select($this->db->quoteName(['id', 'size']))
            ->from($this->table())
            ->where($this->free())
            ->order($this->name('created_at') . ', ' . $this->name('id'))
            ->bind(':now', $now, ParameterType::INTEGER);
        $candidates = $this->db->setQuery($query, 0, self::BATCH_TRACES)->loadObjectList();

        if (!$candidates) {
            return null;
        }

        $ids = [];
        $bytes = self::BODY_BYTES;
        $groups = [];
        $group = 0;
        $groupBytes = 0;
        foreach ($candidates as $row) {
            $size = (int) $row->size;
            $bytes += self::bytesInRequest($size);
            if ($ids !== [] && $bytes > self::BATCH_BYTES) {
                break;
            }

            if ($groupBytes > 0 && $groupBytes + $size > self::FETCH_BYTES) {
                $group++;
                $groupBytes = 0;
            }
            $groupBytes += $size;
            $ids[] = $groups[$group][] = (int) $row->id;
        }

        // The condition is checked again on each row, so another run cannot claim it too.
        $until = $now + self::CLAIM_SECONDS;
        $query = $this->query()
            ->update($this->table())
            ->set($this->name('claim') . ' = :token')
            ->set($this->name('claimed_until') . ' = :until')
            ->where($this->free())
            ->bind(':token', $token)
            ->bind(':until', $until, ParameterType::INTEGER)
            ->bind(':now', $now, ParameterType::INTEGER);
        $query->whereIn($this->name('id'), $ids);
        $this->db->setQuery($query)->execute();

        $traces = [];
        $damaged = [];
        foreach ($groups as $group) {
            $query = $this->query()
                ->select($this->db->quoteName(
                    ['id', 'uuid', 'payload', 'extension_version', 'wire_version', 'created_at', 'size']
                ))
                ->from($this->table())
                ->where($this->name('claim') . ' = :token')
                ->order($this->name('created_at') . ', ' . $this->name('id'))
                ->bind(':token', $token);
            $query->whereIn($this->name('id'), $group);
            $rows = $this->db->setQuery($query)->loadObjectList();

            // Each row is dropped once decoded, so no payload is held as text and bytes.
            while (($row = array_shift($rows)) !== null) {
                $payload = base64_decode((string) $row->payload, true);

                $header = [
                    'id' => (string) $row->uuid,
                    'w' => (int) $row->wire_version,
                    'v' => (string) $row->extension_version,
                    't' => (string) $row->created_at,
                ];

                if (
                    $payload === false
                    || $payload === ''
                    || strlen($payload) !== (int) $row->size
                    || $header['id'] === ''
                    || $header['v'] === ''
                    || $header['w'] <= 0
                    || self::header($header) === null
                ) {
                    $damaged[] = (int) $row->id;
                    continue;
                }

                $traces[] = ['key' => (int) $row->id, 'payload' => $payload] + $header;
            }
        }

        $this->delete($damaged);

        return ['traces' => $traces, 'damaged' => count($damaged)];
    }

    public function release(string $token): void
    {
        $query = $this->query()
            ->update($this->table())
            ->set($this->name('claim') . ' = NULL')
            ->set($this->name('claimed_until') . ' = NULL')
            ->where($this->name('claim') . ' = :token')
            ->bind(':token', $token);

        $this->db->setQuery($query)->execute();
    }

    public function delete(array $keys): void
    {
        if ($keys === []) {
            return;
        }

        $query = $this->query()->delete($this->table());
        $query->whereIn($this->name('id'), array_map('intval', $keys));

        $this->db->setQuery($query)->execute();
    }

    public function expire(int $before): int
    {
        $now = time();
        $created = gmdate('Y-m-d\TH:i:s\Z', $before);
        $query = $this->query()
            ->delete($this->table())
            ->where($this->free())
            ->where($this->name('created_at') . ' < :before')
            ->bind(':now', $now, ParameterType::INTEGER)
            ->bind(':before', $created);

        $this->db->setQuery($query)->execute();

        return $this->db->getAffectedRows();
    }

    public function clear(): int
    {
        $this->db->setQuery($this->query()->delete($this->table()))->execute();

        return $this->db->getAffectedRows();
    }

    /** The condition for a row that no run holds. Binds `:now`. */
    private function free(): string
    {
        return '(' . $this->name('claim') . ' IS NULL OR ' . $this->name('claimed_until') . ' <= :now)';
    }

    /** Unquoted: the framework does not replace the prefix inside double quotes. */
    private function table(): string
    {
        return self::TABLE;
    }

    /** quoteName() answers with a string for a string. */
    private function name(string $name): string
    {
        return (string) $this->db->quoteName($name); // @phpstan-ignore cast.string
    }

    /** getQuery(true) is deprecated in Joomla 6, createQuery() does not exist in 4.4. */
    public static function newQuery(DatabaseInterface $db): QueryInterface
    {
        /** @var array{DatabaseInterface, string} $create */
        $create = [$db, 'createQuery'];

        return is_callable($create) ? $create() : $db->getQuery(true);
    }

    private function query(): QueryInterface
    {
        return self::newQuery($this->db);
    }
}
