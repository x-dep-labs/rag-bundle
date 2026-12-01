<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use XDep\AiBundle\XDepAiBundle;
use XDep\RagBundle\Command\ReindexCommand;
use XDep\RagBundle\Index\Index;
use XDep\RagBundle\Search\Search;
use XDep\RagBundle\Source\Record;
use XDep\RagBundle\Tests\Support\ListSource;
use XDep\RagBundle\XDepRagBundle;

final class BundleBootTest extends TestCase
{
    private string $projectDir;
    private mixed $exceptionHandler;

    protected function setUp(): void
    {
        $this->exceptionHandler = self::exceptionHandler();
        $this->projectDir = sys_get_temp_dir().'/xdep-rag-bundle-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
        // symfony/error-handler до 7.4 ставит при загрузке ядра свой обработчик исключений и не снимает его.
        while (null !== self::exceptionHandler() && self::exceptionHandler() !== $this->exceptionHandler) {
            restore_exception_handler();
        }
    }

    private static function exceptionHandler(): mixed
    {
        $handler = set_exception_handler(null);
        restore_exception_handler();

        return $handler;
    }

    public function testBundleBootsNextToAiCore(): void
    {
        $projectDir = $this->projectDir;
        $kernel = new class('test', true, $projectDir) extends Kernel {
            public function __construct(string $environment, bool $debug, private readonly string $dir)
            {
                parent::__construct($environment, $debug);
            }

            public function registerBundles(): iterable
            {
                return [new XDepAiBundle(), new XDepRagBundle()];
            }

            public function registerContainerConfiguration(LoaderInterface $loader): void
            {
            }

            public function getProjectDir(): string
            {
                return $this->dir;
            }
        };

        $kernel->boot();

        self::assertArrayHasKey('XDepAiBundle', $kernel->getBundles());
        self::assertArrayHasKey('XDepRagBundle', $kernel->getBundles());

        $kernel->shutdown();
    }

    public function testServicesAreWiredOnDoctrineSqlite(): void
    {
        $projectDir = $this->projectDir;
        $kernel = new class('test', false, $projectDir) extends Kernel {
            public function __construct(string $environment, bool $debug, private readonly string $dir)
            {
                parent::__construct($environment, $debug);
            }

            public function registerBundles(): iterable
            {
                return [
                    new FrameworkBundle(), new SecurityBundle(), new TwigBundle(), new DoctrineBundle(), new DoctrineMigrationsBundle(),
                    new XDepAiBundle(), new XDepRagBundle(),
                ];
            }

            public function registerContainerConfiguration(LoaderInterface $loader): void
            {
                $loader->load(static function (ContainerBuilder $container): void {
                    $container->loadFromExtension('framework', ['secret' => 'test', 'test' => true, 'http_method_override' => false, 'handle_all_throwables' => true, 'php_errors' => ['log' => true]]);
                    $container->loadFromExtension('security', ['firewalls' => ['main' => ['security' => false]]]);
                    $container->loadFromExtension('twig', ['default_path' => sys_get_temp_dir()]);
                    $container->loadFromExtension('doctrine', ['dbal' => ['url' => 'sqlite:///:memory:'], 'orm' => ['enable_native_lazy_objects' => true]]);
                    $container->setParameter('xdep_ai.admin_role', 'ROLE_ADMIN');
                });
            }

            public function getProjectDir(): string
            {
                return $this->dir;
            }

            public function getCacheDir(): string
            {
                return $this->dir.'/cache';
            }

            public function getLogDir(): string
            {
                return $this->dir.'/log';
            }
        };

        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');

        self::assertInstanceOf(Search::class, $container->get(Search::class));
        self::assertInstanceOf(Index::class, $container->get(Index::class));
        self::assertInstanceOf(ReindexCommand::class, $container->get(ReindexCommand::class));

        // Таблицы модуля лежат в соединении по умолчанию: пересборка и поиск работают сквозь контейнер.
        $db = $container->get('database_connection');
        $schema = new Schema();
        foreach (glob(\dirname(__DIR__).'/migrations/Version*.php') ?: [] as $file) {
            require_once $file;
            (new ('XDep\\RagBundle\\Migrations\\'.basename($file, '.php'))($db, new NullLogger()))->up($schema);
        }
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }
        $container->get(Index::class)->rebuild(new ListSource('articles', [new Record('1', 'Доставка курьером', 'Курьер доставляет заказы по городу.')]));
        self::assertCount(1, $container->get(Search::class)->find('доставка курьером'));

        $kernel->shutdown();
    }
}
