<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use XDep\RagBundle\Controller\AdminController;
use XDep\RagBundle\Gaps\GapLog;
use XDep\RagBundle\Index\Index;
use XDep\RagBundle\Search\Search;
use XDep\RagBundle\Source\Record;
use XDep\RagBundle\Source\Sources;
use XDep\RagBundle\Tests\Support\ListSource;
use XDep\RagBundle\Tests\Support\TestDatabase;
use XDep\RagBundle\Text\Words;

final class AdminControllerTest extends TestCase
{
    public const string TOKEN = 'верный-токен';

    private AdminController $controller;
    private GapLog $gaps;

    protected function setUp(): void
    {
        $db = TestDatabase::create();
        $clock = new MockClock('2026-11-16 12:00:00');
        $words = new Words();
        $index = new Index($db, $words, $clock, 200);
        $source = new ListSource('articles', [new Record('1', 'Доставка курьером', 'Курьер доставляет заказы по городу.')]);
        $index->rebuild($source);
        $index->rebuild(new ListSource('removed', [new Record('1', 'Склад самокатов', 'Самокаты стоят на полке.')]));
        $this->gaps = new GapLog($db, $words, $clock, 30);

        $this->controller = new AdminController(new Sources([$source]), $index, new Search($index, $words), $this->gaps, 'ROLE_ADMIN', 200, 4);
        $tokens = new class implements CsrfTokenManagerInterface {
            public function getToken(string $tokenId): CsrfToken
            {
                return new CsrfToken($tokenId, AdminControllerTest::TOKEN);
            }

            public function refreshToken(string $tokenId): CsrfToken
            {
                return $this->getToken($tokenId);
            }

            public function removeToken(string $tokenId): ?string
            {
                return null;
            }

            public function isTokenValid(CsrfToken $token): bool
            {
                return AdminControllerTest::TOKEN === $token->getValue();
            }
        };
        $granted = new class implements AuthorizationCheckerInterface {
            public function isGranted(mixed $attribute, mixed $subject = null, ?\Symfony\Component\Security\Core\Authorization\AccessDecision $accessDecision = null): bool
            {
                return true;
            }
        };
        $twig = new Environment(new ArrayLoader([
            '@XDepRag/admin/knowledge.html.twig' => 'q={{ query }};hits={{ hits|length }}',
            '@XDepRag/admin/gaps.html.twig' => 'days={{ days }}',
        ]));
        $this->controller->setContainer(new ServiceLocator([
            'security.authorization_checker' => static fn (): AuthorizationCheckerInterface => $granted,
            'security.csrf.token_manager' => static fn (): CsrfTokenManagerInterface => $tokens,
            'twig' => static fn (): Environment => $twig,
        ]));
    }

    public function testSearchProbeFindsNothingOnGet(): void
    {
        $response = $this->controller->knowledge(Request::create('/knowledge?q=доставка+курьером', 'GET'));

        self::assertSame('q=;hits=0', $response->getContent(), 'Ссылка с ?q= ничего не ищет');
    }

    public function testSearchProbeAnswersPostWithToken(): void
    {
        $response = $this->controller->knowledge(Request::create('/knowledge', 'POST', ['q' => 'доставка курьером', '_token' => self::TOKEN]));

        self::assertSame('q=доставка курьером;hits=1', $response->getContent());
    }

    public function testSearchProbeSkipsRetiredSourcesBeforeIndexCleanup(): void
    {
        $response = $this->controller->knowledge(Request::create('/knowledge', 'POST', ['q' => 'самокаты', '_token' => self::TOKEN]));

        self::assertSame('q=самокаты;hits=0', $response->getContent());
    }

    public function testSearchProbeRefusesPostWithoutToken(): void
    {
        $this->expectException(\Symfony\Component\Security\Core\Exception\AccessDeniedException::class);

        $this->controller->knowledge(Request::create('/knowledge', 'POST', ['q' => 'доставка курьером']));
    }

    public function testGapsPeriodIsClampedToRetentionAndSameForQuery(): void
    {
        $this->gaps->note(GapLogTest::turnFor('Вопрос про доставку холодильника'));

        self::assertSame('days=30', $this->controller->gaps(Request::create('/knowledge/gaps', 'GET', ['days' => '90']))->getContent());
        self::assertSame('days=7', $this->controller->gaps(Request::create('/knowledge/gaps', 'GET', ['days' => '7']))->getContent());
    }
}
