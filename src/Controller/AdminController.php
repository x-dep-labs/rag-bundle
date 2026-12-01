<?php

declare(strict_types=1);

namespace XDep\RagBundle\Controller;

use Doctrine\DBAL\Exception as DbalException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use XDep\RagBundle\Gaps\GapLog;
use XDep\RagBundle\Index\Index;
use XDep\RagBundle\Search\Search;
use XDep\RagBundle\Source\Sources;

/**
 * Раздел «База знаний» в настройках ИИ: источники и индекс, проверка поиска, вопросы без ответа.
 */
final class AdminController extends AbstractController
{
    private const string CSRF = 'xdep_rag_admin';
    private const string REINDEX_FLASH = 'xdep_rag_reindex_';
    private const string GAP_CLEANUP_FLASH = 'xdep_rag_gap_cleanup';
    private const int QUERY_LIMIT = 300;

    public function __construct(
        private readonly Sources $sources,
        private readonly Index $index,
        private readonly Search $search,
        private readonly GapLog $gaps,
        private readonly string $adminRole,
        private readonly int $fragmentSize,
        private readonly int $perTurn,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function knowledge(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->adminRole);
        try {
            $states = $this->index->states();
        } catch (DbalException $error) {
            $states = null;
            $this->logFailure('чтение состояния индекса', $error);
        }
        $rows = [];
        foreach ($this->sources->all() as $key => $source) {
            $rows[$key] = ['label' => $source->label(), 'state' => $states[$key] ?? null];
        }
        $ticket = $request->query->all()['index_result'] ?? null;
        $report = $request->hasSession() && \is_string($ticket) && 1 === preg_match('/\A[a-f0-9]{24}\z/', $ticket)
            ? (self::flashes($request)->get(self::REINDEX_FLASH.$ticket)[0] ?? null)
            : null;

        return $this->render('@XDepRag/admin/knowledge.html.twig', [
            'sources' => $rows,
            'refused' => $this->sources->refused(),
            'orphans' => array_keys(array_diff_key($states ?? [], $rows)),
            'index_state_unavailable' => null === $states,
            'index_report' => $report,
            ...$this->probe($request, $rows),
            'query_limit' => self::QUERY_LIMIT,
            'fragment_size' => $this->fragmentSize,
            'per_turn' => $this->perTurn,
        ]);
    }

    /**
     * @param array<string, mixed> $sources
     *
     * @return array<string, mixed>
     */
    private function probe(Request $request, array $sources): array
    {
        $probe = ['query' => '', 'hits' => [], 'hit_links' => [], 'search_source' => '', 'search_error' => null, 'search_field' => null, 'search_submitted' => false];
        // Вопрос принимается через POST с CSRF. Адрес страницы не содержит текст вопроса.
        if (!$request->isMethod('POST')) {
            return $probe;
        }
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Страница устарела: обновите её и повторите.');
        }
        $raw = $request->request->getString('q');
        $query = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $raw) ?? trim($raw);
        $source = $request->request->getString('search_source');
        $probe['query'] = $query;
        $probe['search_source'] = $source;
        $probe['search_submitted'] = true;
        if ('' === $query || mb_strlen($query) > self::QUERY_LIMIT) {
            $probe['search_error'] = '' === $query ? 'Введите вопрос.' : \sprintf('Сократите вопрос до %d знаков.', self::QUERY_LIMIT);
            $probe['search_field'] = 'q';
        } elseif ('' !== $source && !isset($sources[$source])) {
            $probe['search_error'] = 'Выбранный источник недоступен. Выберите источник из списка.';
            $probe['search_field'] = 'search_source';
        } else {
            try {
                $included = '' === $source ? array_map('strval', array_keys($sources)) : [$source];
                $probe['hits'] = $this->search->find($query, [], $this->perTurn, $included);
                foreach ($probe['hits'] as $hit) {
                    if (self::isSourceLink($hit->url)) {
                        $probe['hit_links'][$hit->ref] = $hit->url;
                    }
                }
            } catch (DbalException $error) {
                $this->logFailure('проверка поиска', $error);
                $probe['search_error'] = 'Поиск не удалось выполнить. Обновите страницу и повторите проверку.';
            }
        }

        return $probe;
    }

    private static function isSourceLink(?string $url): bool
    {
        if (null === $url || 1 === preg_match('/[\x00-\x20\x7F\\\\]/', $url)) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return !str_starts_with($url, '//');
        }
        $parts = parse_url($url);

        return \is_array($parts) && isset($parts['host']) && !isset($parts['user'])
            && \in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true);
    }

    public function reindex(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->adminRole);
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Страница устарела: обновите её и повторите.');
        }
        $all = $this->sources->all();
        $only = $request->request->getString('source');
        if ('' !== $only && !isset($all[$only])) {
            throw $this->createNotFoundException('Источник больше не подключён.');
        }
        $chosen = '' === $only ? $all : [$only => $all[$only]];

        $report = ['rows' => [], 'failed' => false, 'cleanup' => null, 'cleanup_failed' => false];
        foreach ($chosen as $key => $source) {
            $label = $source->label();
            try {
                $result = $this->index->rebuild($source);
                $report['rows'][] = ['key' => $key, 'label' => $label, 'ok' => true] + $result;
            } catch (\Throwable $error) {
                $report['rows'][] = ['key' => $key, 'label' => $label, 'ok' => false];
                $report['failed'] = true;
                $this->logFailure('пересборка источника '.$key, $error);
            }
        }
        if ('' === $only) {
            try {
                $report['cleanup'] = $this->index->forgetAllExcept(array_keys($all));
            } catch (DbalException $error) {
                $report['cleanup_failed'] = $report['failed'] = true;
                $this->logFailure('очистка отключённых источников', $error);
            }
        }
        $ticket = bin2hex(random_bytes(12));
        self::flashes($request)->set(self::REINDEX_FLASH.$ticket, [$report]);

        return $this->redirectToRoute('xdep_rag_admin_knowledge', ['index_result' => $ticket, '_fragment' => 'knowledge-index-feedback']);
    }

    /** Флеш-сообщения сессии. Сессия Symfony их несёт; без них страницам базы знаний некуда положить итог действия. */
    private static function flashes(Request $request): FlashBagInterface
    {
        $session = $request->getSession();
        if (!$session instanceof FlashBagAwareSessionInterface) {
            throw new \LogicException('Страницам базы знаний нужна сессия с флеш-сообщениями.');
        }

        return $session->getFlashBag();
    }

    private function logFailure(string $action, \Throwable $error): void
    {
        $this->logger?->error('База знаний: {action}: {class} в {file}:{line}.', [
            'action' => $action, 'class' => $error::class, 'file' => $error->getFile(), 'line' => $error->getLine(),
        ]);
    }

    public function gaps(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->adminRole);
        $filter = $this->gapFilter($request);
        $retention = $this->gaps->retentionDays();
        $options = array_values(array_unique([min(7, $retention), min(30, $retention), min(90, $retention), $retention]));
        try {
            $report = $this->gaps->report($filter['days'], $filter['skill'] ?? '', $filter['reason'] ?? '', $filter['page'] ?? 1,
                $filter['through'] ?? null, $filter['group'] ?? '');
        } catch (DbalException $error) {
            $report = null;
            $this->logFailure('чтение вопросов без ответа', $error);
        }

        return $this->render('@XDepRag/admin/gaps.html.twig', [
            'days' => $filter['days'], 'options' => $options, 'filter' => $filter, 'report' => $report,
            'reasons' => GapLog::REASONS, 'retention_days' => $retention,
            'query_limit' => self::QUERY_LIMIT,
            'cleanup_result' => $request->hasSession() ? (self::flashes($request)->get(self::GAP_CLEANUP_FLASH)[0] ?? null) : null,
        ]);
    }

    public function cleanupGaps(Request $request): Response
    {
        $this->denyAccessUnlessGranted($this->adminRole);
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Страница устарела: обновите её и повторите.');
        }
        try {
            $result = ['count' => $this->gaps->removeExpired()];
        } catch (DbalException $error) {
            $result = ['count' => null];
            $this->logFailure('очистка просроченных вопросов', $error);
        }
        self::flashes($request)->set(self::GAP_CLEANUP_FLASH, [$result]);

        return $this->redirectToRoute('xdep_rag_admin_gaps', $this->gapFilter($request) + ['_fragment' => 'gap-cleanup-result']);
    }

    /** @return array{days: int, skill?: string, reason?: string, group?: string, page?: int, through?: int} */
    private function gapFilter(Request $request): array
    {
        $query = $request->query->all();
        $text = static fn (string $name): string => \is_string($query[$name] ?? null) ? trim($query[$name]) : '';
        $positive = static fn (string $name): int|false => filter_var($text($name), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $retention = $this->gaps->retentionDays();
        $requestedDays = $positive('days');
        $days = min(\in_array($requestedDays, [7, 30, 90, $retention], true) ? $requestedDays : 30, $retention);
        $filter = ['days' => $days];
        $skill = $text('skill');
        $reason = $text('reason');
        $group = $text('group');
        $page = $positive('page');
        $through = $positive('through');
        if (1 === preg_match('#\A[\p{L}\p{M}\p{N}_./-]{1,64}\z#u', $skill)) {
            $filter['skill'] = $skill;
        }
        if (\in_array($reason, GapLog::REASONS, true)) {
            $filter['reason'] = $reason;
        }
        if (1 === preg_match('/\A[a-f0-9]{32}\z/', $group)) {
            $filter['group'] = $group;
        }
        if (false !== $page && $page > 1) {
            $filter['page'] = min(100000, $page);
        }
        if (false !== $through) {
            $filter['through'] = $through;
        }

        return $filter;
    }
}
