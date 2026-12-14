<?php

declare(strict_types=1);

namespace Drupal\Core\Cache;

use Lab\Store;
use PDO;
use RuntimeException;
use function Lab\raises;
use function Lab\same;

require __DIR__ . '/Store.php';

// Run in a standalone PHP process. Only CacheTagsChecksumTrait is upstream.
// See docs/research/experiments.md for the source revision and the limits of this test.
$file = realpath($argv[1] ?? '');
if ($argc !== 2 || !$file || !is_file($file)
    || hash_file('sha256', $file) !== 'ca5842d090a0a00681fe2ac76bfd11292bd71f412bbce8ce77e79372ea684c55') {
    fwrite(STDERR, "Pass the pinned Drupal CacheTagsChecksumTrait.php file described in docs/research/experiments.md.\n");
    exit(2);
}
require $file;

// Stand-ins for the two names used by the trait. No Drupal bootstrap.
final class Cache
{
    public static function mergeTags(array ...$groups): array
    {
        return array_values(array_unique(array_merge(...$groups)));
    }
}

interface CacheTagsChecksumInterface
{
    public const INVALID_CHECKSUM_WHILE_IN_TRANSACTION = -1;
}

final class Root
{
    private array $callbacks = [];
    public bool $reject = false;

    public function __construct(public readonly PDO $db)
    {
    }

    public function inTransaction(): bool
    {
        return $this->db->inTransaction();
    }

    public function transactionManager(): self
    {
        return $this;
    }

    public function addPostTransactionCallback(callable $callback): void
    {
        if ($this->reject) {
            throw new RuntimeException('Registration rejected.');
        }
        $this->callbacks[] = $callback;
    }

    public function finish(bool $commit): void
    {
        $commit ? $this->db->commit() : $this->db->rollBack();
        $callbacks = $this->callbacks;
        $this->callbacks = [];
        foreach ($callbacks as $callback) {
            $callback($commit);
        }
    }
}

final class Checksum
{
    use CacheTagsChecksumTrait;

    public function __construct(private readonly Root $root)
    {
    }

    protected function getDatabaseConnection(): Root
    {
        return $this->root;
    }

    protected function doInvalidateTags(array $tags): void
    {
        $bump = $this->root->db->prepare(
            'INSERT INTO counts (tag, n) VALUES (?, 1) ON CONFLICT (tag) DO UPDATE SET n = counts.n + 1'
        );
        foreach ($tags as $tag) {
            $bump->execute([$tag]);
        }
    }

    protected function getTagInvalidationCounts(array $tags): array
    {
        return $this->root->db->query('SELECT tag, n FROM counts')->fetchAll(PDO::FETCH_KEY_PAIR);
    }
}

foreach (['commit', 'rollback', 'rollback then reset', 'rollback then checksum', 'rejected registration', 'discard child'] as $case) {
    Store::run(null, static function (Store $store) use ($case): void {
        $db = $store->connect();
        $db->exec('CREATE TABLE counts (tag TEXT PRIMARY KEY, n INTEGER NOT NULL)');
        $db->exec("CREATE TABLE pages (slug TEXT); INSERT INTO pages VALUES ('draft')");
        $reader = $store->connect();
        $root = new Root($db);
        $cache = new Checksum($root);
        $tags = ['page:1'];
        $original = $cache->getCurrentChecksum($tags);
        $db->beginTransaction();
        if ($case === 'discard child') {
            $db->exec('SAVEPOINT nested');
        }
        $db->exec("UPDATE pages SET slug = 'published'");
        if ($case === 'rejected registration') {
            $root->reject = true;
            raises(RuntimeException::class, static fn () => $cache->invalidateTags($tags));
            $root->reject = false;
        } else {
            $cache->invalidateTags($tags);
            same(false, $cache->isValid($original, $tags));
            same('-1', $cache->getCurrentChecksum($tags));
        }
        if ($case === 'discard child') {
            $db->exec('ROLLBACK TO SAVEPOINT nested');
            $db->exec('RELEASE SAVEPOINT nested');
        }
        if (!in_array($case, ['commit', 'discard child'], true)) {
            $root->finish(false);
            same('draft', $reader->query('SELECT slug FROM pages')->fetchColumn());
            if ($case === 'rollback then reset') {
                $cache->reset();
            } elseif ($case === 'rollback then checksum') {
                same($original, $cache->getCurrentChecksum($tags));
            }
            $db->beginTransaction();
            $db->exec("UPDATE pages SET slug = 'published'");
            $cache->invalidateTags($tags);
        }
        $root->finish(true);

        $slug = $reader->query('SELECT slug FROM pages')->fetchColumn();
        $count = (int) $reader->query('SELECT COALESCE(SUM(n), 0) FROM counts')->fetchColumn();
        $stale = (new Checksum(new Root($reader)))->isValid($original, $tags);
        $missed = in_array($case, ['rollback', 'rejected registration'], true);
        same($case === 'discard child' ? 'draft' : 'published', $slug);
        same($missed ? 0 : 1, $count);
        same($missed, $stale);
        printf("PASS  Drupal trait  %-26s  slug=%s  invalidations=%d  old checksum accepted=%s\n",
            $case, $slug, $count, $stale ? 'yes' : 'no');
    });
}
