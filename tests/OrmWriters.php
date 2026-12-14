<?php

declare(strict_types=1);

namespace Lab;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Illuminate\Container\Container;
use Illuminate\Database\Connection as LaravelConnection;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\Dispatcher;
use IndexNowKit\Attribute\AttributeReader;
use IndexNowKit\Attribute\IndexNow;
use IndexNowKit\Attribute\ParamExtractor;
use IndexNowKit\Doctrine\IndexNowListener;
use IndexNowKit\Doctrine\Middleware\IndexNowMiddleware;
use IndexNowKit\Laravel\Eloquent\EloquentSubjectReader;
use IndexNowKit\Laravel\Eloquent\IndexNowObserver;
use IndexNowKit\Transaction\TransactionStaging;
use IndexNowKit\Url\AttributeUrlResolver;
use IndexNowKit\Url\GuardedUrlResolver;
use IndexNowKit\Url\ObjectChangeHandler;
use IndexNowKit\Url\RouteUrlResolverInterface;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/Store.php';

#[ORM\Entity]
#[ORM\Table(name: 'posts')]
#[IndexNow(route: 'show', params: ['slug' => 'slug'])]
class DoctrinePost
{
    #[ORM\Id, ORM\Column(type: 'integer')]
    public int $id;

    #[ORM\Column]
    public string $slug;
}

#[IndexNow(route: 'show', params: ['slug' => 'slug'])]
final class EloquentPost extends Model
{
    protected $table = 'posts';
    protected $connection = 'pages';
    public $timestamps = false;
}

function changeHandler(): ObjectChangeHandler
{
    $router = new class implements RouteUrlResolverInterface {
        public function locales(array|string $locales): array
        {
            return [null];
        }

        public function generate(string $route, array $params, ?string $locale = null, ?string $host = null): string
        {
            return 'https://example.test/pages/' . $params['slug'];
        }
    };
    $reader = new AttributeReader();
    $extractor = new ParamExtractor(new EloquentSubjectReader());
    $resolver = new AttributeUrlResolver($reader, $extractor, $router);
    return new ObjectChangeHandler($reader, new GuardedUrlResolver($resolver, $reader), $extractor);
}

/** @return array{Connection, Closure} */
function doctrineWriter(Store $store, string $driver, ?Closure $collect): array
{
    $staging = new TransactionStaging(sink: $collect);
    $config = new Configuration();
    $config->enableNativeLazyObjects(true);
    $config->setMetadataDriverImpl(new AttributeDriver([__DIR__]));
    if ($collect !== null) {
        $config->setMiddlewares([new IndexNowMiddleware($staging)]);
    }
    $db = DriverManager::getConnection($store->dbal($driver), $config);
    $em = new EntityManager($db, $config);
    if ($collect !== null) {
        $observer = new IndexNowListener(changeHandler(...), null, $staging, sink: $collect);
        $em->getEventManager()->addEventListener(IndexNowListener::EVENTS, $observer);
    }

    return [$db, static function () use ($em): array {
        $em->clear();
        $page = $em->find(DoctrinePost::class, 1);
        $old = $page->slug;
        $page->slug = 'published';
        $em->flush();
        return [$page->id, $old, $page->slug];
    }];
}

function eloquentConnection(Store $store, string $name, ?DatabaseTransactionsManager $manager): LaravelConnection
{
    $class = $store->socket === null ? SQLiteConnection::class : PostgresConnection::class;
    $db = new $class($store->connect(), $store->database, '', ['name' => $name]);
    if ($manager !== null) {
        $db->setTransactionManager($manager);
    }
    return $db;
}

/** @return array{LaravelConnection, Closure} */
function eloquentWriter(Store $store, ?DatabaseTransactionsManager $manager, ?Closure $collect): array
{
    $db = eloquentConnection($store, 'pages', $manager);
    Model::setConnectionResolver(new ConnectionResolver(['pages' => $db]));
    Model::setEventDispatcher(new Dispatcher(new Container()));
    if ($collect !== null) {
        $observer = new IndexNowObserver(changeHandler(...), $collect);
        EloquentPost::updated($observer->updated(...));
    }
    return [$db, static function (): array {
        $page = EloquentPost::findOrFail(1);
        $old = $page->slug;
        $page->slug = 'published';
        same(true, $page->save());
        return [$page->id, $old, $page->slug];
    }];
}
